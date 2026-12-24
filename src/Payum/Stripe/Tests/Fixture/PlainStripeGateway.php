<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests\Fixture;

use Payum\Stripe\AbstractStripeGateway;

/**
 * Only what every Stripe gateway shares.
 */
final class PlainStripeGateway extends AbstractStripeGateway
{
    public function name(): string
    {
        return 'Stripe';
    }

    public function configClass(): string
    {
        return PlainStripeConfig::class;
    }
}
