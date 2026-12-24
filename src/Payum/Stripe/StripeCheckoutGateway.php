<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Gateway\Capability;
use Payum\Stripe\Handler\CheckoutAuthorizeHandler;
use Payum\Stripe\Handler\CheckoutCancelHandler;
use Payum\Stripe\Handler\CheckoutCaptureHandler;
use Payum\Stripe\Handler\CheckoutNotifyHandler;
use Payum\Stripe\Handler\CheckoutSavePaymentMethodHandler;
use Payum\Stripe\Handler\CheckoutSyncHandler;
use Payum\Stripe\Handler\DeletePaymentMethodHandler;
use Payum\Stripe\Handler\RefundHandler;

final class StripeCheckoutGateway extends AbstractStripeGateway
{
    public function name(): string
    {
        return 'Stripe Checkout';
    }

    public function configClass(): string
    {
        return StripeCheckoutConfig::class;
    }

    public function handlers(): array
    {
        return [
            CheckoutCaptureHandler::class,
            CheckoutAuthorizeHandler::class,
            CheckoutCancelHandler::class,
            CheckoutSyncHandler::class,
            CheckoutNotifyHandler::class,
            CheckoutSavePaymentMethodHandler::class,
            DeletePaymentMethodHandler::class,
            RefundHandler::class,
        ];
    }

    public function capabilities(): array
    {
        return [
            Capability::PartialCapture,
            Capability::StoredPaymentMethods,
            Capability::Recurring,
            Capability::ThreeDSecure,
            ...parent::capabilities(),
        ];
    }
}
