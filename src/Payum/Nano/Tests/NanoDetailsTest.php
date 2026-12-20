<?php

declare(strict_types=1);

namespace Payum\Nano\Tests;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Result\PaymentStatus;
use Payum\Nano\NanoDetails;
use PHPUnit\Framework\TestCase;

final class NanoDetailsTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, PaymentStatus}>
     */
    public static function provideDetails(): iterable
    {
        yield 'never captured' => [[], PaymentStatus::New];
        yield 'waiting for the transfer' => [[
            NanoDetails::STATUS => NanoDetails::STATUS_PENDING,
        ], PaymentStatus::Pending];
        yield 'transfer arrived' => [[
            NanoDetails::STATUS => NanoDetails::STATUS_CAPTURED,
        ], PaymentStatus::Captured];
        yield 'refused' => [[
            NanoDetails::STATUS => NanoDetails::STATUS_FAILED,
        ], PaymentStatus::Failed];
        yield 'something else' => [[
            NanoDetails::STATUS => 'bogus',
        ], PaymentStatus::Unknown];
    }

    /**
     * @dataProvider provideDetails
     *
     * @param array<string, mixed> $details
     */
    public function testShouldMapDetailsToAStatus(array $details, PaymentStatus $status): void
    {
        $this->assertSame($status, NanoDetails::status(new ArrayObject($details)));
    }
}
