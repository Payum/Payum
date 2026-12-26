<?php

declare(strict_types=1);

namespace Payum\Core\Result;

use DateTimeImmutable;
use Money\Money;

/**
 * One charge the PSP made on a subscription it schedules.
 */
final class Renewal
{
    /**
     * @param string $transactionId the PSP's id for the charge or invoice
     * @param bool $isFirst the charge that started the subscription rather than a renewal of it
     * @param array<string, mixed> $details what the gateway's handlers need in the payment's details to refund or sync it
     * @param list<string> $references other ids the PSP's webhooks name this charge by
     */
    public function __construct(
        public readonly string $transactionId,
        public readonly Money $amount,
        public readonly PaymentStatus $status,
        public readonly bool $isFirst = false,
        public readonly ?Failure $failure = null,
        public readonly ?DateTimeImmutable $periodEnd = null,
        public readonly array $details = [],
        public readonly array $references = [],
    ) {
    }
}
