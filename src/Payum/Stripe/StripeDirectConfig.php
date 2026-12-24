<?php

declare(strict_types=1);

namespace Payum\Stripe;

final class StripeDirectConfig extends StripeConfig
{
    public function getGatewayClass(): string
    {
        return StripeDirectGateway::class;
    }
}
