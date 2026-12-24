<?php

declare(strict_types=1);

namespace Payum\Stripe;

final class StripeCheckoutConfig extends StripeConfig
{
    public function getGatewayClass(): string
    {
        return StripeCheckoutGateway::class;
    }
}
