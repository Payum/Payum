<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests\Fixture;

use Payum\Stripe\StripeConfig;

final class PlainStripeConfig extends StripeConfig
{
    public function getGatewayClass(): string
    {
        return PlainStripeGateway::class;
    }
}
