<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Exception\LogicException;
use Stripe\Charge;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\SetupIntent;
use Stripe\StripeClient;
use Stripe\Webhook;
use function array_filter;

final class StripeApi
{
    private const EXPAND = ['latest_charge', 'payment_method'];

    private ?StripeClient $client = null;

    public function __construct(
        private readonly StripeConfig $config,
    ) {
    }

    public function publishableKey(): string
    {
        return $this->config->publishableKey;
    }

    public function client(): StripeClient
    {
        return $this->client ??= new StripeClient([
            'api_key' => $this->config->secretKey,
            'app_info' => [
                'name' => Constants::PAYUM_STRIPE_APP_NAME,
                'url' => Constants::PAYUM_URL,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function createIntent(array $params, ?string $idempotencyKey = null): PaymentIntent
    {
        return $this->client()->paymentIntents->create($params + [
            'expand' => self::EXPAND,
        ], self::options($idempotencyKey));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function updateIntent(string $id, array $params): PaymentIntent
    {
        return $this->client()->paymentIntents->update($id, $params + [
            'expand' => self::EXPAND,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function confirmIntent(string $id, array $params, ?string $idempotencyKey = null): PaymentIntent
    {
        return $this->client()->paymentIntents->confirm($id, $params + [
            'expand' => self::EXPAND,
        ], self::options($idempotencyKey));
    }

    public function retrieveIntent(string $id): PaymentIntent
    {
        return $this->client()->paymentIntents->retrieve($id, [
            'expand' => self::EXPAND,
        ]);
    }

    /**
     * @param int|null $amount in the currency's smallest unit; null captures everything that was authorized
     */
    public function captureIntent(string $id, ?int $amount = null, ?string $idempotencyKey = null): PaymentIntent
    {
        return $this->client()->paymentIntents->capture($id, array_filter([
            'amount_to_capture' => $amount,
            'expand' => self::EXPAND,
        ], static fn (mixed $value): bool => null !== $value), self::options($idempotencyKey));
    }

    public function cancelIntent(string $id, ?string $idempotencyKey = null): PaymentIntent
    {
        return $this->client()->paymentIntents->cancel($id, [
            'expand' => self::EXPAND,
        ], self::options($idempotencyKey));
    }

    /**
     * @param array<string, mixed> $params
     */
    public function createSetup(array $params, ?string $idempotencyKey = null): SetupIntent
    {
        return $this->client()->setupIntents->create($params + [
            'expand' => ['payment_method', 'latest_attempt'],
        ], self::options($idempotencyKey));
    }

    public function retrieveSetup(string $id): SetupIntent
    {
        return $this->client()->setupIntents->retrieve($id, [
            'expand' => ['payment_method', 'latest_attempt'],
        ]);
    }

    public function retrieveCharge(string $id): Charge
    {
        return $this->client()->charges->retrieve($id);
    }

    /**
     * @param array<string, mixed> $params names either a payment_intent or a charge
     */
    public function refund(array $params, ?string $idempotencyKey = null): Refund
    {
        return $this->client()->refunds->create($params, self::options($idempotencyKey));
    }

    /**
     * @throws SignatureVerificationException
     * @throws UnexpectedValueException
     */
    public function verifyEvent(string $payload, string $signature): Event
    {
        if (null === $this->config->webhookSecret) {
            throw new LogicException('Set the webhookSecret of the Stripe gateway config to receive webhooks.');
        }

        return Webhook::constructEvent($payload, $signature, $this->config->webhookSecret);
    }

    /**
     * @return array{idempotency_key?: string}
     */
    public static function options(?string $idempotencyKey): array
    {
        return null === $idempotencyKey ? [] : [
            'idempotency_key' => $idempotencyKey,
        ];
    }
}
