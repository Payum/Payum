<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Config\GatewayConfig;
use Payum\Core\Exception\InvalidArgumentException;

/**
 * The credentials every Stripe gateway needs.
 */
abstract class StripeConfig implements GatewayConfig
{
    /**
     * @param string|null $webhookSecret the signing secret of the webhook endpoint (whsec_…). Without it the
     *                                   gateway cannot receive webhooks
     */
    public function __construct(
        public readonly string $publishableKey,
        public readonly string $secretKey,
        public readonly ?string $webhookSecret = null,
    ) {
        if ('' === $publishableKey || '' === $secretKey) {
            throw new InvalidArgumentException('Stripe needs both a publishable key and a secret key.');
        }

        if ('' === $webhookSecret) {
            throw new InvalidArgumentException('The Stripe webhook secret cannot be empty. Leave it out when the gateway receives no webhooks.');
        }
    }
}
