<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Gateway\Capability;
use Payum\Stripe\Handler\DeletePaymentMethodHandler;
use Payum\Stripe\Handler\DirectAuthorizeHandler;
use Payum\Stripe\Handler\DirectCaptureHandler;

/**
 * Charges a payment method the application already has, from the server.
 */
final class StripeDirectGateway extends AbstractStripeGateway
{
    public function name(): string
    {
        return 'Stripe Direct';
    }

    public function configClass(): string
    {
        return StripeDirectConfig::class;
    }

    public function handlers(): array
    {
        return [DirectCaptureHandler::class, DirectAuthorizeHandler::class, DeletePaymentMethodHandler::class, ...parent::handlers()];
    }

    public function capabilities(): array
    {
        return [
            Capability::ThreeDSecure,
            Capability::PartialCapture,
            Capability::StoredPaymentMethods,
            Capability::Recurring,
            ...parent::capabilities(),
        ];
    }
}
