<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests\Fixture;

use Payum\Core\Gateway\Capability;
use Payum\Stripe\AbstractStripeGateway;

/**
 * What every Stripe gateway shares, with a capture that charges the payment's stored method.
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

    public function handlers(): array
    {
        return [ChargingCaptureHandler::class, ...parent::handlers()];
    }

    public function capabilities(): array
    {
        return [Capability::StoredPaymentMethods, Capability::Recurring, ...parent::capabilities()];
    }
}
