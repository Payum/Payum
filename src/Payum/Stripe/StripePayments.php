<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Command\Initiator;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\StoredCredential;
use Payum\Core\Model\StoredPaymentMethodInterface;
use Payum\Core\Result\AuthorizeResult;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Stripe\Handler\NotifyHandler;
use Stripe\Charge;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use function array_filter;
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
     *
     * @throws ApiErrorException
     */
    public function charge(Context $context, string $captureMethod, ?string $paymentMethod = null): PaymentIntent
    {
        $params = $this->params($context, $captureMethod) + [
            'payment_method' => $paymentMethod ?? $context->storedPaymentMethod()?->getReference(),
            'confirm' => true,
        ];

        if (Initiator::Merchant === $context->storedCredential()?->initiator) {
            $params['off_session'] = true;
        } else {
            $params['return_url'] = $context->token()?->getTargetUrl();
        }

        if (! isset($params['return_url'])) {
            unset($params['return_url']);
            // Without a page to come back to, only methods that need no redirect can be used.
            $params['automatic_payment_methods'] = [
                'enabled' => true,
                'allow_redirects' => 'never',
            ];
        }

        $intent = $this->api->createIntent($params, $context->idempotencyKey());
        StripeState::writeIntent($context->state(), $intent);

        return $intent;
    }

    /**
     * The id of the payment's customer at Stripe, created there the first time.
     */
    public function customer(Context $context): ?string
    {
        $customer = $context->storedPaymentMethod()?->getCustomer() ?? $context->customer();

        if (null === $customer) {
            return null;
        }

        return $customer->getGatewayCustomerId((string) $context->gatewayName())
            ?? $this->api->client()->customers->create(array_filter([
                'email' => $customer->getEmail(),
                'name' => $customer->getName(),
            ]))->id;
    }

    public function captureResult(Context $context, PaymentIntent $intent): CaptureResult
    {
        StripeState::writeIntent($context->state(), $intent);

        $result = match ($intent->status) {
            PaymentIntent::STATUS_SUCCEEDED => new CaptureResult(StripeState::status($context->state()), transactionId: $intent->id, capturedAmount: $intent->amount_received),
            PaymentIntent::STATUS_CANCELED => CaptureResult::canceled(),
            PaymentIntent::STATUS_REQUIRES_ACTION => CaptureResult::pending(self::redirect($intent)),
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD => CaptureResult::failed(self::failure($intent)),
            default => CaptureResult::pending(),
        };

        $method = $this->storedPaymentMethod($context, $intent);

        return $method instanceof StoredPaymentMethodDetails ? $result->withStoredPaymentMethod($method) : $result;
    }

    public function authorizeResult(Context $context, PaymentIntent $intent): AuthorizeResult
    {
        StripeState::writeIntent($context->state(), $intent);

        $result = match ($intent->status) {
            PaymentIntent::STATUS_SUCCEEDED => new AuthorizeResult(StripeState::status($context->state()), transactionId: $intent->id),
            PaymentIntent::STATUS_REQUIRES_CAPTURE => AuthorizeResult::authorized($intent->id, $intent->amount),
            PaymentIntent::STATUS_CANCELED => new AuthorizeResult(PaymentStatus::Canceled, transactionId: $intent->id),
            PaymentIntent::STATUS_REQUIRES_ACTION => AuthorizeResult::pending(self::redirect($intent)),
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD => AuthorizeResult::failed(self::failure($intent)),
            default => AuthorizeResult::pending(),
        };

        $method = $this->storedPaymentMethod($context, $intent);

        return $method instanceof StoredPaymentMethodDetails ? $result->withStoredPaymentMethod($method) : $result;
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

    private static function redirect(PaymentIntent $intent): ?Redirect
    {
        $url = $intent->next_action->redirect_to_url->url ?? null;

        return null === $url ? null : new Redirect($url);
    }

    private static function failure(PaymentIntent $intent): Failure
    {
        return StripeFailure::fromIntent($intent) ?? new Failure(FailureReason::Declined, $intent->status);
    }
}
