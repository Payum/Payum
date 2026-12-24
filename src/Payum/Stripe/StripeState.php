<?php

declare(strict_types=1);

namespace Payum\Stripe;

use ArrayAccess;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Result\PaymentStatus;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\Dispute;
use Stripe\PaymentIntent;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;

/**
 * Reads and writes what the gateways keep in a payment's details.
 *
 * A payment made through a PaymentIntent keeps it under `payment_intent`. One charged by a 1.x gateway has
 * the fields of its Charge at the top level. A Checkout Session is kept under `checkout_session`.
 */
final class StripeState
{
    public const BY_CUSTOMER = 'customer';

    public const BY_MERCHANT = 'merchant';

    public const INTENT = 'payment_intent';

    public const SESSION = 'checkout_session';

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
     * Writes the session's PaymentIntent too, when the session was read with it.
     *
     * @param ArrayAccess<string, mixed> $state
     * @param self::BY_*|null $canceledBy
     */
    public static function writeSession(ArrayAccess $state, Session $session, ?string $canceledBy = null): void
    {
        $previous = self::sessionId($state) === $session->id ? $state[self::SESSION] : [];
        $intent = $session->payment_intent ?? null;

        $state[self::SESSION] = [
            'id' => $session->id,
            'status' => $session->status,
            'payment_status' => $session->payment_status,
            'canceled_by' => Session::STATUS_EXPIRED === $session->status ? $canceledBy ?? $previous['canceled_by'] ?? null : null,
        ];

        if ($intent instanceof PaymentIntent) {
            self::writeIntent($state, $intent);
        }
    }

    /**
     * @param ArrayAccess<string, mixed> $state
     */
    public static function sessionId(ArrayAccess $state): ?string
    {
        $session = $state[self::SESSION] ?? null;

        return is_array($session) ? ($session['id'] ?? null) : null;
    }

    /**
     * Whether the session had not been completed when it was last read.
     *
     * @param ArrayAccess<string, mixed> $state
     */
    public static function hasUnfinishedSession(ArrayAccess $state): bool
    {
        return null !== self::sessionId($state) && Session::STATUS_COMPLETE !== $state[self::SESSION]['status'];
    }

    /**
     * @param ArrayAccess<string, mixed> $state
     */
    public static function isCanceledByMerchant(ArrayAccess $state): bool
    {
        return null !== self::sessionId($state) && self::BY_MERCHANT === $state[self::SESSION]['canceled_by'];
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
        $settled = is_array($intent) && in_array($intent['status'] ?? null, [PaymentIntent::STATUS_SUCCEEDED, PaymentIntent::STATUS_REQUIRES_CAPTURE], true);

        if (! $settled && null !== self::sessionId($state)) {
            return self::sessionStatus($state[self::SESSION], is_array($intent) ? $intent : null);
        }

        return is_array($intent) ? self::intentStatus($intent) : self::chargeStatus(ArrayObject::ensureArrayObject($state));
    }

    /**
     * The customer can try as many cards as they like while the session is open, and none once it is over.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed>|null $intent
     */
    private static function sessionStatus(array $session, ?array $intent): PaymentStatus
    {
        return match (true) {
            null !== $session['canceled_by'] => PaymentStatus::Canceled,
            Session::STATUS_EXPIRED === $session['status'] => PaymentStatus::Expired,
            Session::STATUS_OPEN === $session['status'] => PaymentStatus::Pending,
            // A session for nothing has no PaymentIntent.
            null === $intent => Session::PAYMENT_STATUS_UNPAID === $session['payment_status'] ? PaymentStatus::Pending : PaymentStatus::Captured,
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD === $intent['status'] => PaymentStatus::Failed,
            default => self::intentStatus($intent),
        };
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
