<?php

declare(strict_types=1);

namespace Payum\Stripe;

final class StripeDirectConfig extends StripeConfig
{
    /**
     * @param bool $cardForm whether to show Payum's card form when there is no payment method to charge. It sends card
     *                       numbers to your server, which Stripe has to allow on your account
     */
    public function __construct(
        string $publishableKey,
        string $secretKey,
        ?string $webhookSecret = null,
        public readonly bool $cardForm = false,
    ) {
        parent::__construct($publishableKey, $secretKey, $webhookSecret);
    }

    public function getGatewayClass(): string
    {
        return StripeDirectGateway::class;
    }
}
