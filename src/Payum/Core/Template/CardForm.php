<?php

declare(strict_types=1);

namespace Payum\Core\Template;

use DateTime;
use Payum\Core\Model\CreditCard;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Security\SensitiveValue;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;
use function array_filter;
use function array_reverse;
use function is_array;
use function is_string;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_split;
use function trim;

/**
 * Collects a card on the merchant's own site. Whoever uses it handles raw card data, with the PCI DSS duties
 * that brings.
 */
final class CardForm
{
    public const TEMPLATE = '@PayumCore/card_form.html.twig';

    /**
     * The name the form's fields are grouped under.
     */
    public const FIELD = 'payum_card';

    public const REQUIRED = 'required';

    public const INVALID = 'invalid';

    public const EXPIRED = 'expired';

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The card the customer posted, or the form to show them: empty at first, and with an error per field when
     * what they posted cannot be a card.
     */
    public function submit(ServerRequestInterface $request): CreditCard | RenderTemplate
    {
        $body = $request->getParsedBody();
        $fields = is_array($body) ? ($body[self::FIELD] ?? null) : null;

        if (! is_array($fields)) {
            return new RenderTemplate(self::TEMPLATE);
        }

        $holder = self::field($fields, 'holder');
        $number = (string) preg_replace('/[\s-]+/', '', self::field($fields, 'number'));
        $expiry = self::field($fields, 'expiry');
        $cvc = self::field($fields, 'cvc');
        $expireAt = self::parseExpiry($expiry);

        $errors = array_filter([
            'holder' => '' === $holder ? self::REQUIRED : null,
            'number' => match (true) {
                '' === $number => self::REQUIRED,
                ! self::isCardNumber($number) => self::INVALID,
                default => null,
            },
            'expiry' => match (true) {
                '' === $expiry => self::REQUIRED,
                null === $expireAt => self::INVALID,
                $expireAt->format('Y-m') < $this->clock->now()->format('Y-m') => self::EXPIRED,
                default => null,
            },
            'cvc' => match (true) {
                '' === $cvc => self::REQUIRED,
                // American Express prints four digits.
                1 !== preg_match(1 === preg_match('/^3[47]/', $number) ? '/^\d{4}$/D' : '/^\d{3}$/D', $cvc) => self::INVALID,
                default => null,
            },
        ]);

        if ([] !== $errors) {
            // The number and the CVC never go back into a page.
            return new RenderTemplate(self::TEMPLATE, [
                'errors' => $errors,
                'holder' => new SensitiveValue($holder),
                'expiry' => new SensitiveValue($expiry),
            ]);
        }

        $card = new CreditCard();
        $card->setHolder($holder);
        $card->setNumber($number);
        $card->setSecurityCode($cvc);
        $card->setExpireAt($expireAt);

        return $card;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function field(array $fields, string $name): string
    {
        $value = $fields[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The last day of the month the card names, which is the last one it works on.
     */
    private static function parseExpiry(string $expiry): ?DateTime
    {
        if (1 !== preg_match('/^(0?[1-9]|1[0-2])\s*[\/-]\s*(?:20)?(\d{2})$/D', $expiry, $matches)) {
            return null;
        }

        return new DateTime(sprintf('last day of 20%s-%02d', $matches[2], (int) $matches[1]));
    }

    private static function isCardNumber(string $number): bool
    {
        if (1 !== preg_match('/^\d{12,19}$/D', $number) || '' === trim($number, '0')) {
            return false;
        }

        $sum = 0;

        foreach (array_reverse(str_split($number)) as $i => $digit) {
            $digit = (int) $digit * (1 + $i % 2);
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        return 0 === $sum % 10;
    }
}
