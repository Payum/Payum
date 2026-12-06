<?php

declare(strict_types=1);

namespace Payum\Nano\Tests;

use Money\Currency;
use Money\Money;
use Payum\Core\Exception\InvalidArgumentException;
use Payum\Nano\NanoAmount;
use PHPUnit\Framework\TestCase;
use const PHP_INT_MAX;

final class NanoAmountTest extends TestCase
{
    /**
     * @return iterable<string, array{int|string, string}>
     */
    public static function provideAmounts(): iterable
    {
        yield 'one minor unit' => [1, '1000000000000000000000000'];
        yield 'one XNO' => [1000000, '1000000000000000000000000000000'];
        yield 'one and a half XNO' => [1500000, '1500000000000000000000000000000'];
        yield 'every digit kept' => [123456789012345, '123456789012345000000000000000000000000'];
        yield 'the most an account can hold, rounded down to a minor unit' => ['340282366920938', '340282366920938000000000000000000000000'];
    }

    /**
     * @dataProvider provideAmounts
     */
    public function testShouldConvertMinorUnitsToRawExactly(int|string $minorUnits, string $raw): void
    {
        $this->assertSame($raw, NanoAmount::toRaw(new Money($minorUnits, new Currency('XNO'))));
    }

    public function testShouldRefuseMoreThanAnAccountCanHold(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('2^128 - 1');

        NanoAmount::toRaw(new Money('340282366920939', new Currency('XNO')));
    }

    public function testShouldRefuseTheLargestIntegerAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NanoAmount::toRaw(new Money(PHP_INT_MAX, new Currency('XNO')));
    }

    public function testShouldRefuseAnotherCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('XNO only, not EUR');

        NanoAmount::toRaw(new Money(100, new Currency('EUR')));
    }

    public function testShouldRefuseZero(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NanoAmount::toRaw(new Money(0, new Currency('XNO')));
    }

    public function testShouldRefuseANegativeAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NanoAmount::toRaw(new Money(-1, new Currency('XNO')));
    }

    public function testShouldCompareRawAmountsBeyondIntegerRange(): void
    {
        $this->assertSame(0, NanoAmount::compare(NanoAmount::MAX_RAW, '0' . NanoAmount::MAX_RAW));
        $this->assertSame(1, NanoAmount::compare(NanoAmount::MAX_RAW, '340282366920938463463374607431768211454'));
        $this->assertSame(-1, NanoAmount::compare('999999999999999999999999999999', '1000000000000000000000000000000'));
        $this->assertSame(1, NanoAmount::compare('1000000000000000000000000000001', '1000000000000000000000000000000'));
        $this->assertSame(0, NanoAmount::compare('0', '000'));
    }

    public function testShouldRefuseToCompareSomethingThatIsNotARawAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NanoAmount::compare('1e30', '1');
    }
}
