<?php

declare(strict_types=1);

namespace Payum\Stripe;

final class StripeJsConfig extends StripeConfig
{
    public function getGatewayClass(): string
    {
        return StripeJsGateway::class;
    }
}
