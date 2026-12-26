<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests\Fixture;

use LogicException;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\Secret;
use function array_intersect_key;
use function array_shift;
use function json_encode;
use function sprintf;

/**
 * Answers the Stripe SDK with queued responses and records what it sent.
 */
final class FakeStripe implements ClientInterface
{
    /**
     * @var list<array{method: string, path: string, params: array<string, mixed>, headers: list<string>}>
     */
    public array $sent = [];

    /**
     * @var list<array{0: int, 1: array<string, mixed>}|null>
     */
    private array $responses = [];

    public static function install(): self
    {
        $fake = new self();
        ApiRequestor::setHttpClient($fake);

        return $fake;
    }

    /**
     * @param array<string, mixed> $body
     */
    public function willAnswer(array $body, int $status = 200): self
    {
        $this->responses[] = [$status, $body];

        return $this;
    }

    /**
     * An intent that is created or updated, and still has to be confirmed.
     *
     * @param array<string, mixed> $overrides
     */
    public function willStart(array $overrides = []): self
    {
        return $this->willAnswer(self::intent('requires_confirmation', $overrides));
    }

    /**
     * @param array<string, mixed> $intent what confirming comes to
     */
    public function willCharge(array $intent): self
    {
        return $this->willStart(array_intersect_key($intent, [
            'id' => true,
            'amount' => true,
            'currency' => true,
            'payment_method' => true,
        ]))->willAnswer($intent);
    }

    /**
     * Takes the request, and loses the connection before it can answer.
     */
    public function willHangUp(): self
    {
        $this->responses[] = null;

        return $this;
    }

    public function willDecline(string $code, ?string $declineCode = null): self
    {
        return $this->willAnswer([
            'error' => [
                'type' => 'card_error',
                'code' => $code,
                'decline_code' => $declineCode,
                'message' => 'Your card was declined.',
                'payment_intent' => self::intent('requires_payment_method', [
                    'last_payment_error' => [
                        'code' => $code,
                        'decline_code' => $declineCode,
                    ],
                ]),
            ],
        ], 402);
    }

    /**
     * @param list<string|Secret> $headers
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->sent[] = [
            'method' => $method,
            'path' => (string) parse_url($absUrl, PHP_URL_PATH),
            'params' => $params,
            'headers' => array_map(strval(...), $headers),
        ];

        if ([] === $this->responses) {
            throw new LogicException(sprintf('No answer queued for %s %s.', $method, $absUrl));
        }

        [$status, $body] = array_shift($this->responses) ?? throw new ApiConnectionException('Could not connect to Stripe.');

        return [json_encode($body, JSON_THROW_ON_ERROR), $status, []];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function intent(string $status, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'status' => $status,
            'amount' => 1234,
            'amount_received' => 'succeeded' === $status ? 1234 : 0,
            'currency' => 'eur',
            'client_secret' => 'pi_1_secret_x',
            'latest_charge' => 'succeeded' === $status || 'requires_capture' === $status ? self::charge() : null,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function charge(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'ch_1',
            'object' => 'charge',
            'payment_method' => 'pm_1',
            'amount' => 1234,
            'amount_refunded' => 0,
            'currency' => 'eur',
            'status' => 'succeeded',
            'captured' => true,
            'paid' => true,
            'refunded' => false,
            'disputed' => false,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function session(string $status, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'cs_1',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'status' => $status,
            'payment_status' => 'unpaid',
            'payment_intent' => null,
            'setup_intent' => null,
            'amount_total' => 1234,
            'currency' => 'eur',
            'customer' => null,
            'success_url' => null,
            'url' => 'open' === $status ? 'https://checkout.stripe.com/c/pay/cs_1' : null,
        ];
    }
}
