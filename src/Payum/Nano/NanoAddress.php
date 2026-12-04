<?php

declare(strict_types=1);

namespace Payum\Nano;

use function array_values;
use function bindec;
use function ceil;
use function chr;
use function decbin;
use function hex2bin;
use function max;
use function ord;
use function pack;
use function preg_match;
use function str_pad;
use function strlen;
use function strpos;
use function strrev;
use function substr;
use function unpack;

/**
 * A nano_ (or legacy xrb_) account: 52 base32 characters of public key, then 8 of checksum.
 */
final class NanoAddress
{
    private const ALPHABET = '13456789abcdefghijkmnopqrstuwxyz';

    private const BLAKE2B_IV = '6a09e667f3bcc908bb67ae8584caa73b3c6ef372fe94f82ba54ff53a5f1d36f1510e527fade682d19b05688c2b3e6c1f1f83d9abfb41bd6b5be0cd19137e2179';

    private const BLAKE2B_SIGMA = [
        [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15],
        [14, 10, 4, 8, 9, 15, 13, 6, 1, 12, 0, 2, 11, 7, 5, 3],
        [11, 8, 12, 0, 5, 2, 15, 13, 10, 14, 3, 6, 7, 1, 9, 4],
        [7, 9, 3, 1, 13, 12, 11, 14, 2, 6, 5, 10, 4, 0, 15, 8],
        [9, 0, 5, 7, 2, 4, 10, 15, 14, 1, 11, 12, 6, 8, 3, 13],
        [2, 12, 6, 10, 0, 11, 8, 3, 4, 13, 7, 5, 15, 14, 1, 9],
        [12, 5, 1, 15, 14, 13, 4, 10, 0, 7, 6, 3, 9, 2, 8, 11],
        [13, 11, 7, 14, 12, 1, 3, 9, 5, 0, 15, 4, 8, 6, 2, 10],
        [6, 15, 14, 9, 11, 3, 0, 8, 12, 2, 13, 7, 1, 4, 10, 5],
        [10, 2, 8, 4, 7, 6, 1, 5, 15, 11, 9, 14, 3, 12, 13, 0],
    ];

    public static function isValid(string $address): bool
    {
        if (1 !== preg_match('/^(?:nano|xrb)_([13][13456789abcdefghijkmnopqrstuwxyz]{59})$/D', $address, $matches)) {
            return false;
        }

        $keyBits = substr(self::decode(substr($matches[1], 0, 52)), 4);
        $checksum = strrev(self::blake2b(self::bitsToBytes($keyBits), 5));

        return substr($matches[1], 52) === self::encode(self::bytesToBits($checksum));
    }

    private static function decode(string $chars): string
    {
        $bits = '';

        for ($i = 0, $length = strlen($chars); $i < $length; ++$i) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $chars[$i])), 5, '0', STR_PAD_LEFT);
        }

        return $bits;
    }

    private static function encode(string $bits): string
    {
        $chars = '';

        for ($i = 0, $length = strlen($bits); $i < $length; $i += 5) {
            $chars .= self::ALPHABET[(int) bindec(substr($bits, $i, 5))];
        }

        return $chars;
    }

    private static function bytesToBits(string $bytes): string
    {
        $bits = '';

        for ($i = 0, $length = strlen($bytes); $i < $length; ++$i) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }

        return $bits;
    }

    private static function bitsToBytes(string $bits): string
    {
        $bytes = '';

        for ($i = 0, $length = strlen($bits); $i < $length; $i += 8) {
            $bytes .= chr((int) bindec(substr($bits, $i, 8)));
        }

        return $bytes;
    }

    /**
     * Unkeyed BLAKE2b (RFC 7693). ext-sodium cannot produce the 5-byte digest Nano checksums use: its
     * generichash refuses outputs shorter than 16 bytes, and a shorter BLAKE2b is not a truncated longer one.
     */
    private static function blake2b(string $message, int $outputLength): string
    {
        /** @var array<int, int> $iv */
        $iv = array_values(unpack('J8', (string) hex2bin(self::BLAKE2B_IV)));
        $h = $iv;
        $h[0] ^= 0x01010000 ^ $outputLength;

        $length = strlen($message);
        $blocks = max(1, (int) ceil($length / 128));

        for ($block = 0; $block < $blocks; ++$block) {
            $chunk = substr($message, $block * 128, 128);
            $isLast = $block === $blocks - 1;
            $counter = $isLast ? $length : ($block + 1) * 128;
            /** @var array<int, int> $m */
            $m = array_values(unpack('P16', str_pad($chunk, 128, "\0")));

            $v = [...$h, ...$iv];
            $v[12] ^= $counter;

            if ($isLast) {
                $v[14] = ~$v[14];
            }

            for ($round = 0; $round < 12; ++$round) {
                $s = self::BLAKE2B_SIGMA[$round % 10];
                self::mix($v, 0, 4, 8, 12, $m[$s[0]], $m[$s[1]]);
                self::mix($v, 1, 5, 9, 13, $m[$s[2]], $m[$s[3]]);
                self::mix($v, 2, 6, 10, 14, $m[$s[4]], $m[$s[5]]);
                self::mix($v, 3, 7, 11, 15, $m[$s[6]], $m[$s[7]]);
                self::mix($v, 0, 5, 10, 15, $m[$s[8]], $m[$s[9]]);
                self::mix($v, 1, 6, 11, 12, $m[$s[10]], $m[$s[11]]);
                self::mix($v, 2, 7, 8, 13, $m[$s[12]], $m[$s[13]]);
                self::mix($v, 3, 4, 9, 14, $m[$s[14]], $m[$s[15]]);
            }

            for ($i = 0; $i < 8; ++$i) {
                $h[$i] ^= $v[$i] ^ $v[$i + 8];
            }
        }

        return substr(pack('P8', ...$h), 0, $outputLength);
    }

    /**
     * @param array<int, int> $v
     */
    private static function mix(array &$v, int $a, int $b, int $c, int $d, int $x, int $y): void
    {
        $v[$a] = self::add($v[$a], self::add($v[$b], $x));
        $v[$d] = self::rotr($v[$d] ^ $v[$a], 32);
        $v[$c] = self::add($v[$c], $v[$d]);
        $v[$b] = self::rotr($v[$b] ^ $v[$c], 24);
        $v[$a] = self::add($v[$a], self::add($v[$b], $y));
        $v[$d] = self::rotr($v[$d] ^ $v[$a], 16);
        $v[$c] = self::add($v[$c], $v[$d]);
        $v[$b] = self::rotr($v[$b] ^ $v[$c], 63);
    }

    /**
     * Addition modulo 2^64. PHP turns an overflowing int sum into a float, so the halves are added apart.
     */
    private static function add(int $x, int $y): int
    {
        $low = ($x & 0xFFFFFFFF) + ($y & 0xFFFFFFFF);
        $high = (($x >> 32) & 0xFFFFFFFF) + (($y >> 32) & 0xFFFFFFFF) + ($low >> 32);

        return (($high & 0xFFFFFFFF) << 32) | ($low & 0xFFFFFFFF);
    }

    private static function rotr(int $x, int $n): int
    {
        return (($x >> $n) & ~(-1 << (64 - $n))) | ($x << (64 - $n));
    }
}
