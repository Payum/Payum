<?php

declare(strict_types=1);

namespace Payum\Nano\Tests;

use Payum\Nano\NanoAddress;
use PHPUnit\Framework\TestCase;

final class NanoAddressTest extends TestCase
{
    // The genesis account, public key E89208DD038FBB269987689621D52292AE9C35941A7484756ECCED92A65093BA.
    public const VALID = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';

    public function testShouldAcceptAValidAddress(): void
    {
        $this->assertTrue(NanoAddress::isValid(self::VALID));
    }

    public function testShouldAcceptTheLegacyXrbPrefix(): void
    {
        $this->assertTrue(NanoAddress::isValid('xrb_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidAddresses(): iterable
    {
        yield 'wrong checksum' => ['nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr4'];
        yield 'one key character changed' => ['nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm737xtoncuohr3'];
        yield 'too short' => ['nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr'];
        yield 'too long' => [self::VALID . '1'];
        yield 'wrong prefix' => ['nan0_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3'];
        yield 'no prefix' => ['3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3'];
        yield 'character outside the alphabet' => ['nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuoh2'];
        yield 'upper case' => ['NANO_3T6K35GI95XU6TERGT6P69CK76OGMITSA8MNIJTPXM9FKCM736XTONCUOHR3'];
        yield 'key wider than 256 bits' => ['nano_4t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3'];
        yield 'trailing newline' => [self::VALID . "\n"];
        yield 'empty' => [''];
    }

    /**
     * @dataProvider provideInvalidAddresses
     */
    public function testShouldRejectAnInvalidAddress(string $address): void
    {
        $this->assertFalse(NanoAddress::isValid($address));
    }
}
