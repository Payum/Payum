<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use function in_array;

final class StripeFailure
{
    private const REFUSALS = [
        'amount_too_large',
        'charge_already_captured',
        'charge_already_refunded',
        'charge_disputed',
        'charge_exceeds_source_limit',
        'payment_intent_unexpected_state',
    ];

    /**
     * Rethrows anything that is a fault rather than Stripe refusing the operation.
     */
    public static function fromException(ApiErrorException $e): Failure
    {
        $error = $e->getError();
        $code = $e->getStripeCode();

        if (! $e instanceof CardException && ! in_array($code, self::REFUSALS, true)) {
            throw $e;
        }

        return self::create($code, $error->decline_code ?? null, $e->getMessage());
    }

    public static function fromIntent(PaymentIntent $intent): ?Failure
    {
        $error = $intent->last_payment_error ?? null;

        return null === $error || PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD !== $intent->status ? null : self::create($error->code ?? null, $error->decline_code ?? null, $error->message ?? null);
    }

    public static function create(?string $code, ?string $declineCode, ?string $message): Failure
    {
        $reason = match ($declineCode ?? $code) {
            'authentication_required', 'payment_intent_action_required', 'payment_intent_authentication_failure', 'setup_intent_authentication_failure' => FailureReason::AuthenticationRequired,
            'expired_card' => FailureReason::ExpiredCard,
            'insufficient_funds' => FailureReason::InsufficientFunds,
            'fraudulent', 'stolen_card', 'lost_card', 'pickup_card', 'merchant_blacklist' => FailureReason::Fraud,
            default => FailureReason::Declined,
        };

        return new Failure($reason, $declineCode ?? $code, $message);
    }
}
