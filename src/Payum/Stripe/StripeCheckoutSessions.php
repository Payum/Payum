<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Money\Money;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Model\PaymentMethodType;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Security\TokenInterface;
use Payum\Stripe\Handler\NotifyHandler;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\SetupIntent;
use function array_filter;
use function array_intersect_key;
use function filter_var;
use function str_contains;
use function strtolower;

/**
 * Opens the pages Stripe hosts, and finds out what became of them.
 */
final class StripeCheckoutSessions
{
    /**
     * The query parameter that says which way the customer left Stripe's page. Anyone can type it, so it only
     * decides what to show next. What happened to the payment is always read from Stripe.
     */
    private const EXIT = 'stripe_checkout';

    private const COMPLETED = 'completed';

    private const LEFT = 'left';

    public function __construct(
        private readonly StripeApi $api,
        private readonly StripePayments $payments,
    ) {
    }

    /**
     * Takes the payment as far as it can go now.
     *
     * @param StripePayments::CAPTURE|StripePayments::AUTHORIZE $captureMethod
     *
     * @return Redirect|PaymentIntent|null null when there is no PaymentIntent, and the state has the outcome
     *
     * @throws ApiErrorException
     */
    public function pay(Context $context, string $captureMethod): Redirect|PaymentIntent|null
    {
        $state = $context->state();

        // Charged by a 1.x gateway.
        if ($state['status']) {
            return null;
        }

        $chargeable = null !== $context->storedPaymentMethod()?->getReference();
        $reusable = null;
        $session = $this->resume($context, $chargeable);

        if ($session instanceof Session) {
            $intent = $session->payment_intent ?? null;
            $intent = $intent instanceof PaymentIntent ? $intent : null;

            if (Session::STATUS_OPEN === $session->status) {
                return new Redirect((string) $session->url);
            }

            if (Session::STATUS_COMPLETE === $session->status && ! $this->canRetry($context, $intent)) {
                return $intent;
            }

            if (Session::STATUS_EXPIRED === $session->status && ($this->hasLeft($context) || StripeState::isCanceledByMerchant($state))) {
                return null;
            }
        } elseif (null !== $id = StripeState::intentId($state)) {
            $intent = $this->api->retrieveIntent($id);
            StripePayments::write($context, $intent);

            $isUnconfirmed = $chargeable && PaymentIntent::STATUS_REQUIRES_CONFIRMATION === $intent->status;

            if (! $isUnconfirmed && ! $this->canRetry($context, $intent)) {
                return $intent;
            }

            $reusable = $intent;
        }

        if ($chargeable) {
            unset($state[StripeState::SESSION]);

            return $this->payments->charge($context, $captureMethod, null, $reusable);
        }

        return $this->openPayment($context, $captureMethod);
    }

    /**
     * The session of the payment or stored method, read from Stripe. One the customer can no longer use is
     * expired first, so that nobody pays on it later.
     *
     * @throws ApiErrorException
     */
    public function resume(Context $context, bool $abandon = false): ?Session
    {
        $state = $context->state();

        if (null === StripeState::sessionId($state)) {
            return null;
        }

        $session = $this->read($context);
        $left = $this->hasLeft($context);

        return Session::STATUS_OPEN === $session->status && ($abandon || $left || ! $this->isUpToDate($context, $session))
            ? $this->expire($context, $left ? StripeState::BY_CUSTOMER : null)
            : $session;
    }

    /**
     * @throws ApiErrorException
     */
    public function read(Context $context): Session
    {
        $state = $context->state();
        $session = $this->api->client()->checkout->sessions->retrieve((string) StripeState::sessionId($state), [
            'expand' => ['payment_intent.latest_charge', 'setup_intent.payment_method'],
        ]);
        self::write($context, $session);

        return $session;
    }

    /**
     * Returns the session as it is when the customer finished, or it expired, just before.
     *
     * @param StripeState::BY_*|null $canceledBy who called the payment off, or null when another session replaces it
     *
     * @throws ApiErrorException
     */
    public function expire(Context $context, ?string $canceledBy): Session
    {
        $state = $context->state();
        try {
            $session = $this->api->client()->checkout->sessions->expire((string) StripeState::sessionId($state));
        } catch (InvalidRequestException $e) {
            $session = $this->read($context);

            if (Session::STATUS_OPEN === $session->status) {
                throw $e;
            }
        }

        self::write($context, $session, $canceledBy);

        return $session;
    }

    /**
     * @throws ApiErrorException
     */
    public function openSetup(Context $context): Redirect
    {
        return $this->open($context, [
            'mode' => Session::MODE_SETUP,
            // Stripe needs either this or a currency, which a stored method does not have.
            'allowed_payment_method_types' => ['card'],
            'customer' => $this->payments->customer($context) ?? throw new LogicException('Stripe saves a payment method for a customer. Set the customer of the StoredPaymentMethod first.'),
            'metadata' => [
                NotifyHandler::MERCHANT_REFERENCE => $context->merchantReference(),
            ],
        ]);
    }

    /**
     * Whether the customer is back from Stripe's page, rather than starting again.
     */
    public function hasReturned(Context $context): bool
    {
        $query = $context->httpRequest()->getQueryParams();

        // Stripe adds payment_intent itself when the customer authenticated a stored method.
        return isset($query[self::EXIT]) || isset($query['payment_intent']);
    }

    public static function savedMethod(Session $session): ?StoredPaymentMethodDetails
    {
        $intent = $session->setup_intent ?? null;
        $method = $intent instanceof SetupIntent && SetupIntent::STATUS_SUCCEEDED === $intent->status ? $intent->payment_method : null;

        if (! $method instanceof PaymentMethod) {
            return null;
        }

        return StoredPaymentMethodDetails::active(
            $method->id,
            type: PaymentMethodType::Card,
            brand: $method->card->brand ?? null,
            last4: $method->card->last4 ?? null,
            expiryMonth: $method->card->exp_month ?? null,
            expiryYear: $method->card->exp_year ?? null,
            gatewayCustomerId: $session->customer->id ?? $session->customer ?? null,
        );
    }

    /**
     * @param StripePayments::CAPTURE|StripePayments::AUTHORIZE $captureMethod
     *
     * @throws ApiErrorException
     */
    private function openPayment(Context $context, string $captureMethod): Redirect
    {
        $payment = $context->payment();
        $params = $this->payments->params($context, $captureMethod);
        $customer = $params['customer'] ?? $context->customer()?->getGatewayCustomerId((string) $context->gatewayName());

        if (isset($params['setup_future_usage']) && null === $customer) {
            throw new LogicException('Stripe saves a payment method for a customer. Set the customer of the payment first.');
        }

        // Stripe refuses the whole payment over an address it cannot read, and the customer can type it on the page.
        $email = filter_var($payment?->getClientEmail() ?? $context->customer()?->getEmail(), FILTER_VALIDATE_EMAIL);

        return $this->open($context, array_filter([
            'mode' => Session::MODE_PAYMENT,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $params['currency'],
                    'unit_amount' => $params['amount'],
                    'product_data' => [
                        'name' => $params['description'] ?? 'Payment ' . $payment?->getNumber(),
                    ],
                ],
            ]],
            'payment_intent_data' => array_intersect_key($params, [
                'capture_method' => true,
                'description' => true,
                'metadata' => true,
                'setup_future_usage' => true,
            ]),
            'metadata' => $params['metadata'],
            'customer' => $customer,
            'customer_email' => null === $customer && false !== $email ? $email : null,
        ], static fn (mixed $value): bool => null !== $value));
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws ApiErrorException
     */
    private function open(Context $context, array $params): Redirect
    {
        $token = $context->token() ?? throw new LogicException('Stripe Checkout sends the customer to a page and back, so it needs a token. Create one with TokenIssuerInterface::create(), or charge a stored payment method.');
        $state = $context->state();
        $key = $context->idempotencyKey();
        $previous = StripeState::sessionId($state);

        $session = $this->api->client()->checkout->sessions->create($params + [
            'success_url' => self::url($token, self::COMPLETED),
            'cancel_url' => self::url($token, self::LEFT),
        ], null === $key ? [] : [
            // With the same key Stripe would answer with the session that can no longer be used.
            'idempotency_key' => null === $previous ? $key : $key . '-' . $previous,
        ]);

        unset($state[StripeState::INTENT]);
        self::write($context, $session);

        return new Redirect((string) $session->url);
    }

    /**
     * @param StripeState::BY_*|null $canceledBy
     */
    private static function write(Context $context, Session $session, ?string $canceledBy = null): void
    {
        StripeState::writeSession($context->state(), $session, $canceledBy, $context->payment()?->getTotalAmount(), $context->payment()?->getCurrencyCode());
    }

    private function canRetry(Context $context, ?PaymentIntent $intent): bool
    {
        return PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD === $intent?->status && ! $this->hasReturned($context);
    }

    private function hasLeft(Context $context): bool
    {
        return self::LEFT === ($context->httpRequest()->getQueryParams()[self::EXIT] ?? null);
    }

    /**
     * Whether the session still asks for the right amount and brings the customer back to the URL they are on.
     */
    private function isUpToDate(Context $context, Session $session): bool
    {
        $token = $context->token();

        if (! $token instanceof TokenInterface) {
            return true;
        }

        $amount = Session::MODE_PAYMENT === $session->mode ? $context->amount() : null;

        return $session->success_url === self::url($token, self::COMPLETED)
            && (! $amount instanceof Money || ($session->amount_total === (int) $amount->getAmount() && $session->currency === strtolower($amount->getCurrency()->getCode())));
    }

    private static function url(TokenInterface $token, string $exit): string
    {
        $url = $token->getTargetUrl();

        return $url . (str_contains($url, '?') ? '&' : '?') . self::EXIT . '=' . $exit;
    }
}
