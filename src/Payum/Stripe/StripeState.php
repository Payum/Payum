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
use function max;
use function str_starts_with;
use function strcasecmp;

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
     * @param int|null $total what the whole payment comes to now. It is recorded when the intent starts and when
     *                        it is paid, and a change after that says nothing about what was paid
     * @param string|null $currency the currency of that total
     */
    public static function writeIntent(ArrayAccess $state, PaymentIntent $intent, ?int $total = null, ?string $currency = null): void
    {
        $previous = $intent->id === self::intentId($state) ? $state[self::INTENT] : [];
        $firstSuccess = PaymentIntent::STATUS_SUCCEEDED === $intent->status && PaymentIntent::STATUS_SUCCEEDED !== ($previous['status'] ?? null);

        if ([] !== $previous && (null === $total || ! $firstSuccess)) {
            $total = $previous['total'] ?? null;
            $currency = $previous['total_currency'] ?? null;
        }

        $charge = $intent->latest_charge ?? null;

        $state[self::INTENT] = [
            'id' => $intent->id,
            'status' => $intent->status,
            'amount' => $intent->amount,
            'total' => $total,
            'total_currency' => $currency,
            'amount_received' => $intent->amount_received ?? 0,
            'currency' => $intent->currency,
            'charge' => $charge instanceof Charge ? $charge->id : $charge,
            'amount_refunded' => $charge instanceof Charge ? ($charge->amount_refunded ?? 0) : ($previous['amount_refunded'] ?? 0),
            'disputed' => $charge instanceof Charge ? ($charge->disputed ?? false) : ($previous['disputed'] ?? false),
            'dispute_status' => $previous['dispute_status'] ?? null,
            'restart' => in_array($intent->status, [PaymentIntent::STATUS_REQUIRES_ACTION, PaymentIntent::STATUS_CANCELED], true) ? ($previous['restart'] ?? null) : null,
        ];
    }

    /**
     * Records that the intent is canceled only to start again, which tells it from one the merchant canceled.
     *
     * @param ArrayAccess<string, mixed> $state
     * @param string|null $paymentMethod what to start again with, empty when the customer has to say, and null when
     *                                   nothing follows
     */
    public static function writeRestart(ArrayAccess $state, ?string $paymentMethod): void
    {
        $state[self::INTENT] = [
            'restart' => $paymentMethod,
        ] + $state[self::INTENT];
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
                0 !== strcasecmp($intent['total_currency'] ?? $intent['currency'], $intent['currency']),
                $intent['amount_received'] < max($intent['amount'], $intent['total'] ?? 0) => PaymentStatus::PartiallyCaptured,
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
