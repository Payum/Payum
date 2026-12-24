<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Command\Initiator;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\StoredCredential;
use Payum\Core\Model\PaymentMethodType;
use Payum\Core\Result\AuthorizeResult;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Challenge;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Stripe\Handler\NotifyHandler;
use Stripe\Charge;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use function array_filter;
use function hash;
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
     *
     * @return array<string, mixed>
     */
    public function params(Context $context, string $captureMethod): array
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
            'customer' => $context->storedCredential() instanceof StoredCredential ? $this->customer($context) : null,
            'setup_future_usage' => true === $context->storedCredential()?->isFirst ? 'off_session' : null,
        ], static fn (mixed $value): bool => null !== $value && '' !== $value);
    }

    /**
     * Charges the payment method the payment is linked to, or the one given. The customer may still have to
     * authenticate when they are present, and comes back to the token's URL.
     *
     * @param self::CAPTURE|self::AUTHORIZE $captureMethod
     * @param string|null $idempotencyKey in place of the command's, for an attempt that replaces another
     *
     * @throws ApiErrorException
     */
    public function charge(Context $context, string $captureMethod, ?string $paymentMethod = null, ?string $idempotencyKey = null): PaymentIntent
    {
        $params = $this->params($context, $captureMethod) + [
            'payment_method' => $paymentMethod ?? $context->storedPaymentMethod()?->getReference(),
            'confirm' => true,
        ];

        $credential = $context->storedCredential();

        // A method can only be saved while its owner is there.
        if (Initiator::Merchant === $credential?->initiator && ! $credential->isFirst) {
            $params['off_session'] = true;
        } else {
            $params['return_url'] = $context->token()?->getTargetUrl();
        }

        if (! isset($params['return_url'])) {
            unset($params['return_url']);
            // Without a page to come back to, the customer can neither be redirected nor authenticate. Stripe
            // refuses error_on_requires_action with automatic payment methods.
            $params += isset($params['off_session']) || ! self::isCard($context, $paymentMethod) ? [
                'automatic_payment_methods' => [
                    'enabled' => true,
                    'allow_redirects' => 'never',
                ],
            ] : [
                'allowed_payment_method_types' => ['card'],
                'error_on_requires_action' => true,
            ];
        }

        $intent = $this->api->createIntent($params, $idempotencyKey ?? $context->idempotencyKey());
        self::write($context, $intent);

        return $intent;
    }

    /**
     * The id of the payment's customer at Stripe, created there the first time.
     */
    public function customer(Context $context): ?string
    {
        $customer = $context->customer();

        if (null === $customer) {
            return null;
        }

        // Stripe refuses a key that comes back with other parameters, so a retry must send the same customer.
        $key = $context->idempotencyKey();

        return $customer->getGatewayCustomerId((string) $context->gatewayName())
            ?? $this->api->client()->customers->create(array_filter([
                'email' => $customer->getEmail(),
                'name' => $customer->getName(),
            ]), null === $key ? [] : [
                'idempotency_key' => hash('sha256', 'customer ' . $key),
            ])->id;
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

    private function storedPaymentMethod(Context $context, PaymentIntent $intent): ?StoredPaymentMethodDetails
    {
        $charge = $intent->latest_charge ?? null;
        $id = $charge instanceof Charge && Charge::STATUS_SUCCEEDED === $charge->status ? $charge->payment_method : null;

        if (true !== $context->storedCredential()?->isFirst || null === $id) {
            return null;
        }

        $card = $charge->payment_method_details->card ?? null;

        return StoredPaymentMethodDetails::active(
            $id,
            type: null === $card ? PaymentMethodType::Other : PaymentMethodType::Card,
            brand: $card->brand ?? null,
            last4: $card->last4 ?? null,
            expiryMonth: $card->exp_month ?? null,
            expiryYear: $card->exp_year ?? null,
            networkTransactionId: $card->network_transaction_id ?? null,
            gatewayCustomerId: $charge->customer ?? null,
        );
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

    private static function isCard(Context $context, ?string $paymentMethod): bool
    {
        return null !== $paymentMethod || PaymentMethodType::Card === $context->storedPaymentMethod()?->getType();
    }

    private static function write(Context $context, PaymentIntent $intent): void
    {
        StripeState::writeIntent($context->state(), $intent, $context->payment()?->getTotalAmount(), $context->payment()?->getCurrencyCode());
    }

    private static function failure(PaymentIntent $intent): Failure
    {
        return StripeFailure::fromIntent($intent) ?? new Failure(FailureReason::Declined, $intent->status);
    }
}
