<?php

declare(strict_types=1);

namespace Payum\Nano;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Result\PaymentStatus;

/**
 * The keys this gateway keeps in a payment's details, and the status they add up to.
 */
final class NanoDetails
{
    public const ACCOUNT = 'nano_account';

    public const AMOUNT_RAW = 'amount_raw';

    public const URI = 'nano_uri';

    public const BLOCK = 'nano_block';

    public const STATUS = 'nano_status';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_FAILED = 'failed';

    /**
     * @param ArrayObject<string, mixed> $details
     */
    public static function status(ArrayObject $details): PaymentStatus
    {
        return match ($details[self::STATUS]) {
            null => PaymentStatus::New,
            self::STATUS_PENDING => PaymentStatus::Pending,
            self::STATUS_CAPTURED => PaymentStatus::Captured,
            self::STATUS_FAILED => PaymentStatus::Failed,
            default => PaymentStatus::Unknown,
        };
    }
}
