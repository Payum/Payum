<?php

declare(strict_types=1);

namespace Payum\Stripe;

use ArrayAccess;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Result\PaymentStatus;
use Stripe\Charge;
use Stripe\Dispute;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;

/**
 * Reads and writes what the gateways keep in a payment's details.
 *
 * A payment made through a PaymentIntent keeps it under `payment_intent`. One charged by a 1.x gateway has
 * the fields of its Charge at the top level.
 */
final class StripeState
{
    public const INTENT = 'payment_intent';

    public const SETUP = 'setup_intent';

    /**
     * @param ArrayAccess<string, mixed> $state
     *
     * @return array{id: string, status: string}|null
     */
    public static function setup(ArrayAccess $state): ?array
    {
        $setup = $state[self::SETUP] ?? null;

        return is_array($setup) && isset($setup['id'], $setup['status']) ? $setup : null;
    }

    /**
     * Leaves out the client secret, which lets whoever holds it act on the payment.
     *
     * @param ArrayAccess<string, mixed> $state
     */
    public static function writeIntent(ArrayAccess $state, PaymentIntent $intent): void
    {
        $previous = is_array($state[self::INTENT] ?? null) ? $state[self::INTENT] : [];
        $charge = $intent->latest_charge ?? null;

        $state[self::INTENT] = [
            'id' => $intent->id,
            'status' => $intent->status,
            'amount' => $intent->amount,
            'amount_received' => $intent->amount_received ?? 0,
            'currency' => $intent->currency,
            'charge' => $charge instanceof Charge ? $charge->id : $charge,
            'amount_refunded' => $charge instanceof Charge ? ($charge->amount_refunded ?? 0) : ($previous['amount_refunded'] ?? 0),
            'disputed' => $charge instanceof Charge ? ($charge->disputed ?? false) : ($previous['disputed'] ?? false),
            'dispute_status' => $previous['dispute_status'] ?? null,
        ];
    }

    /**
     * A charge stays marked as disputed after the dispute is closed, and does not say who won.
     *
     * @param ArrayAccess<string, mixed> $state
     */
    public static function writeDispute(ArrayAccess $state, string $status): void
    {
        $state[self::INTENT] = [
            'dispute_status' => $status,
        ] + $state[self::INTENT];
    }

    /**
     * @param ArrayAccess<string, mixed> $state
     */
    public static function intentId(ArrayAccess $state): ?string
    {
        $intent = $state[self::INTENT] ?? null;

        return is_array($intent) ? ($intent['id'] ?? null) : null;
    }

    /**
     * Leaves out the client secret, as {@see self::writeIntent()} does.
     *
     * @param ArrayAccess<string, mixed> $state
     */
    public static function writeSetup(ArrayAccess $state, SetupIntent $setup): void
    {
        $state[self::SETUP] = [
            'id' => $setup->id,
            'status' => $setup->status,
        ];
    }

    /**
     * The charge a 1.x gateway made.
     *
     * @param ArrayAccess<string, mixed> $state
     */
    public static function legacyChargeId(ArrayAccess $state): ?string
    {
        $id = $state['id'] ?? null;

        return is_string($id) && str_starts_with($id, 'ch_') ? $id : null;
    }

    /**
     * @param ArrayAccess<string, mixed> $state
     */
    public static function status(ArrayAccess $state): PaymentStatus
    {
        $intent = $state[self::INTENT] ?? null;

        return is_array($intent) ? self::intentStatus($intent) : self::chargeStatus(ArrayObject::ensureArrayObject($state));
    }

    /**
     * @param array<string, mixed> $intent
     */
    private static function intentStatus(array $intent): PaymentStatus
    {
        return match ($intent['status'] ?? null) {
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
            PaymentIntent::STATUS_REQUIRES_CONFIRMATION,
            PaymentIntent::STATUS_REQUIRES_ACTION,
            PaymentIntent::STATUS_PROCESSING => PaymentStatus::Pending,
            PaymentIntent::STATUS_REQUIRES_CAPTURE => PaymentStatus::Authorized,
            PaymentIntent::STATUS_CANCELED => PaymentStatus::Canceled,
            PaymentIntent::STATUS_SUCCEEDED => match (true) {
                Dispute::STATUS_LOST === ($intent['dispute_status'] ?? null) => PaymentStatus::ChargedBack,
                (bool) ($intent['disputed'] ?? false) && ! in_array($intent['dispute_status'] ?? null, [Dispute::STATUS_WON, Dispute::STATUS_WARNING_CLOSED], true) => PaymentStatus::Disputed,
                $intent['amount_refunded'] > 0 && $intent['amount_refunded'] >= $intent['amount_received'] => PaymentStatus::Refunded,
                $intent['amount_refunded'] > 0 => PaymentStatus::PartiallyRefunded,
                $intent['amount_received'] < $intent['amount'] => PaymentStatus::PartiallyCaptured,
                default => PaymentStatus::Captured,
            },
            default => PaymentStatus::Unknown,
        };
    }

    private static function chargeStatus(ArrayObject $charge): PaymentStatus
    {
        $status = $charge['status'];
        $succeeded = Constants::STATUS_SUCCEEDED === $status || Constants::STATUS_PAID === $status;

        return match (true) {
            (bool) $charge['error'] => PaymentStatus::Failed,
            ! $status => $charge['card'] ? PaymentStatus::Pending : PaymentStatus::New,
            Constants::STATUS_FAILED === $status => PaymentStatus::Failed,
            (bool) $charge['refunded'] => PaymentStatus::Refunded,
            $succeeded && ! $charge['captured'] => PaymentStatus::Authorized,
            $succeeded && $charge['paid'] => PaymentStatus::Captured,
            default => PaymentStatus::Unknown,
        };
    }
}
