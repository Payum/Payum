<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Command\Initiator;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\StoredCredential;
use Payum\Core\Model\PaymentMethodType;
use Payum\Core\Model\StoredPaymentMethodInterface;
use Payum\Core\Result\AuthorizeResult;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Challenge;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Result;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Stripe\Handler\NotifyHandler;
use Stripe\Charge;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use function array_filter;
use function hash;
use function implode;
use function strtolower;

/**
 * Turns a payment into a PaymentIntent, and a PaymentIntent into a result.
 */
final class StripePayments
{
    public const CAPTURE = 'automatic';

    public const AUTHORIZE = 'manual';

    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    /**
     * The PaymentIntent parameters that come from the payment, whichever way the customer pays.
     *
     * @param self::CAPTURE|self::AUTHORIZE $captureMethod
     * @param PaymentIntent|null $intent the one to use again
     *
     * @return array<string, mixed>
     */
    public function params(Context $context, string $captureMethod, ?PaymentIntent $intent = null): array
    {
        $amount = $context->amount() ?? throw new LogicException('Stripe needs an amount and a currency to take a payment.');
        $payment = $context->payment();

        return array_filter([
            'amount' => (int) $amount->getAmount(),
            'currency' => strtolower($amount->getCurrency()->getCode()),
            'capture_method' => $captureMethod,
            'description' => $payment?->getDescription(),
            'metadata' => [
                NotifyHandler::MERCHANT_REFERENCE => $context->merchantReference(),
            ],
            'customer' => $context->storedCredential() instanceof StoredCredential ? $this->customer($context, $intent) : null,
            'setup_future_usage' => true === $context->storedCredential()?->isFirst ? 'off_session' : null,
        ], static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * Charges the payment method the payment is linked to, or the one given. The customer may still have to
     * authenticate when they are present, and comes back to the token's URL.
     *
     * @param self::CAPTURE|self::AUTHORIZE $captureMethod
     * @param PaymentIntent|null $intent one that is not paid and can be confirmed again
     *
     * @throws ApiErrorException
     */
    public function charge(Context $context, string $captureMethod, ?string $paymentMethod = null, ?PaymentIntent $intent = null): PaymentIntent
    {
        $method = $paymentMethod ?? $context->storedPaymentMethod()?->getReference();
        $isCard = null !== $paymentMethod || PaymentMethodType::Card === $context->storedPaymentMethod()?->getType();
        $credential = $context->storedCredential();
        // A method can only be saved while its owner is there.
        $isOffSession = Initiator::Merchant === $credential?->initiator && ! $credential->isFirst;
        $returnUrl = $isOffSession ? null : $context->token()?->getTargetUrl();

        $params = $this->params($context, $captureMethod, $intent) + [
            'payment_method' => $method,
        ] + (isset($intent->setup_future_usage) ? [
            'setup_future_usage' => '',
        ] : []);
        $attempt = [$method, $params['amount'], $params['currency']];
        // Under the key of an attempt that failed, Stripe would answer with that failure.
        $hasFailed = isset($intent->last_payment_error);

        try {
            // An intent takes no money until it is confirmed. Its id is in the state before that, so a retry can
            // ask Stripe what happened when the answer to the confirmation is lost.
            $intent = $intent instanceof PaymentIntent
                ? $this->api->updateIntent($intent->id, $params)
                : $this->api->createIntent($params + (null === $returnUrl && ! $isCard ? [
                    'automatic_payment_methods' => [
                        'enabled' => true,
                        'allow_redirects' => 'never',
                    ],
                ] : []), self::key($context, 'create', ...$attempt));

            unset($context->state()[StripeState::INTENT]);
            self::write($context, $intent);

            $intent = $this->api->confirmIntent($intent->id, array_filter([
                'payment_method' => $method,
                'return_url' => $returnUrl,
                'off_session' => $isOffSession,
                // Without a page to come back to, the customer can neither be redirected nor authenticate.
                'allowed_payment_method_types' => null === $returnUrl && $isCard ? ['card'] : null,
                'error_on_requires_action' => null === $returnUrl && $isCard && ! $isOffSession,
            ]), $hasFailed ? null : self::key($context, 'confirm', $intent->id, ...$attempt));
        } catch (ApiErrorException $e) {
            $declined = $e->getError()->payment_intent ?? null;

            if (! $intent instanceof PaymentIntent || 'payment_intent_unexpected_state' !== $e->getStripeCode()) {
                if ($declined instanceof PaymentIntent) {
                    self::write($context, $declined);
                }

                throw $e;
            }

            // Another request confirmed it first.
            $intent = $this->api->retrieveIntent($intent->id);
        }

        self::write($context, $intent);

        return $intent;
    }

    /**
     * The id of the payment's customer at Stripe, created there the first time.
     */
    public function customer(Context $context, ?PaymentIntent $intent = null): ?string
    {
        $customer = $context->storedPaymentMethod()?->getCustomer() ?? $context->customer();

        if (null === $customer) {
            return null;
        }

        return $customer->getGatewayCustomerId((string) $context->gatewayName())
            ?? $intent->customer
            ?? $this->api->client()->customers->create(array_filter([
                'email' => $customer->getEmail(),
                'name' => $customer->getName(),
            ]), array_filter([
                'idempotency_key' => self::key($context, 'customer'),
            ]))->id;
    }

    public function captureResult(Context $context, PaymentIntent $intent): CaptureResult
    {
        self::write($context, $intent);

        $result = match ($intent->status) {
            PaymentIntent::STATUS_SUCCEEDED => new CaptureResult(StripeState::status($context->state()), transactionId: $intent->id, capturedAmount: $intent->amount_received),
            PaymentIntent::STATUS_CANCELED => CaptureResult::canceled(),
            PaymentIntent::STATUS_REQUIRES_ACTION => CaptureResult::pending(self::nextAction($intent)),
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD => CaptureResult::failed(self::failure($intent)),
            default => CaptureResult::pending(),
        };

        $method = $this->storedPaymentMethod($context, $intent);

        return $method instanceof StoredPaymentMethodDetails ? $result->withStoredPaymentMethod($method) : $result;
    }

    public function authorizeResult(Context $context, PaymentIntent $intent): AuthorizeResult
    {
        self::write($context, $intent);

        $result = match ($intent->status) {
            PaymentIntent::STATUS_SUCCEEDED => new AuthorizeResult(StripeState::status($context->state()), transactionId: $intent->id),
            PaymentIntent::STATUS_REQUIRES_CAPTURE => AuthorizeResult::authorized($intent->id, $intent->amount),
            PaymentIntent::STATUS_CANCELED => new AuthorizeResult(PaymentStatus::Canceled, transactionId: $intent->id),
            PaymentIntent::STATUS_REQUIRES_ACTION => AuthorizeResult::pending(self::nextAction($intent)),
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD => AuthorizeResult::failed(self::failure($intent)),
            default => AuthorizeResult::pending(),
        };

        $method = $this->storedPaymentMethod($context, $intent);

        return $method instanceof StoredPaymentMethodDetails ? $result->withStoredPaymentMethod($method) : $result;
    }

    /**
     * A key for one of the calls a command makes. Stripe refuses a key that comes back with other parameters.
     */
    public static function key(Context $context, string | int | null ...$parts): ?string
    {
        $key = $context->idempotencyKey();

        return null === $key ? null : hash('sha256', implode(' ', [...$parts, $key]));
    }

    /**
     * What Stripe saved while taking the payment, for a payment linked to a method that has no reference yet.
     */
    public function storedPaymentMethod(Context $context, PaymentIntent $intent): ?StoredPaymentMethodDetails
    {
        $method = $context->storedPaymentMethod();
        $charge = $intent->latest_charge ?? null;

        if (! $method instanceof StoredPaymentMethodInterface || null !== $method->getReference() || ! $charge instanceof Charge || Charge::STATUS_SUCCEEDED !== $charge->status || null === $charge->payment_method) {
            return null;
        }

        $details = $charge->payment_method_details ?? null;
        $mandate = StripePaymentMethod::generatedMandate($details, $charge->customer ?? null);

        if ($mandate instanceof StoredPaymentMethodDetails) {
            return $mandate;
        }

        $card = $details->card ?? null;

        return StoredPaymentMethodDetails::active(
            $charge->payment_method,
            type: StripePaymentMethod::type(null === $card ? ($details->type ?? null) : PaymentMethod::TYPE_CARD),
            brand: $card->brand ?? null,
            last4: $card->last4 ?? null,
            expiryMonth: $card->exp_month ?? null,
            expiryYear: $card->exp_year ?? null,
            networkTransactionId: $card->network_transaction_id ?? null,
            gatewayCustomerId: $charge->customer ?? null,
        );
    }

    /**
     * Reports the method a first payment saved, for a webhook or a sync that learns of the payment before the
     * customer comes back.
     *
     * @template T of Result
     *
     * @param T $result
     *
     * @return T
     */
    public function withSavedMethod(Result $result, Context $context, PaymentIntent $intent): Result
    {
        $method = null === ($intent->setup_future_usage ?? null) ? null : $this->storedPaymentMethod($context, $intent);

        return $method instanceof StoredPaymentMethodDetails ? $result->withStoredPaymentMethod($method) : $result;
    }

    public static function write(Context $context, PaymentIntent $intent): void
    {
        StripeState::writeIntent($context->state(), $intent, $context->payment()?->getTotalAmount(), $context->payment()?->getCurrencyCode());
    }

    /**
     * Stripe sends a card away only for 3-D Secure, and any other method to where it is approved.
     */
    private static function nextAction(PaymentIntent $intent): Challenge|Redirect|null
    {
        $url = $intent->next_action->redirect_to_url->url ?? null;

        return match (true) {
            null === $url => null,
            PaymentMethod::TYPE_CARD === ($intent->payment_method->type ?? null) => new Challenge($url),
            default => new Redirect($url),
        };
    }

    private static function failure(PaymentIntent $intent): Failure
    {
        return StripeFailure::fromIntent($intent) ?? new Failure(FailureReason::Declined, $intent->status);
    }
}
