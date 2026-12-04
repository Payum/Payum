<?php

declare(strict_types=1);

namespace Payum\Nano;

use Money\Money;
use Payum\Core\Exception\InvalidArgumentException;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_repeat;
use function strcmp;
use function strlen;

/**
 * Converts a payment's XNO amount to raw, the unit Nano accounts hold (1 XNO = 10^30 raw).
 *
 * A payment's total is in minor units of XNO, and this gateway reads one minor unit as 10^-6 XNO
 * (one micro-XNO, 10^24 raw), so 1.5 XNO is a total of 1500000. All arithmetic is on decimal strings.
 */
final class NanoAmount
{
    public const CURRENCY = 'XNO';

    public const MINOR_UNIT_DECIMALS = 6;

    public const MAX_RAW = '340282366920938463463374607431768211455';

    private const RAW_DECIMALS = 30;

    public static function toRaw(Money $money): string
    {
        if (self::CURRENCY !== $money->getCurrency()->getCode()) {
            throw new InvalidArgumentException(sprintf('The Nano gateway takes payments in %s only, not %s.', self::CURRENCY, $money->getCurrency()->getCode()));
        }

        $amount = $money->getAmount();

        if (1 !== preg_match('/^[1-9][0-9]*$/D', $amount)) {
            throw new InvalidArgumentException(sprintf('A Nano payment needs a positive whole number of minor units, not %s.', $amount));
        }

        $raw = $amount . str_repeat('0', self::RAW_DECIMALS - self::MINOR_UNIT_DECIMALS);

        if (1 === self::compare($raw, self::MAX_RAW)) {
            throw new InvalidArgumentException(sprintf('%s raw is more than a Nano account can hold (2^128 - 1 raw).', $raw));
        }

        return $raw;
    }

    /**
     * Compares two non-negative integers written in decimal, the way the spaceship operator would.
     */
    public static function compare(string $left, string $right): int
    {
        foreach ([$left, $right] as $value) {
            if (1 !== preg_match('/^[0-9]+$/D', $value)) {
                throw new InvalidArgumentException(sprintf('%s is not a raw amount.', $value));
            }
        }

        $left = ltrim($left, '0');
        $right = ltrim($right, '0');

        return (strlen($left) <=> strlen($right)) ?: (strcmp($left, $right) <=> 0);
    }
}
