<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Gateway\Capability;
use Payum\Stripe\Handler\CancelSubscriptionHandler;
use Payum\Stripe\Handler\DeletePaymentMethodHandler;
use Payum\Stripe\Handler\JsAuthorizeHandler;
use Payum\Stripe\Handler\JsCaptureHandler;
use Payum\Stripe\Handler\JsCreateSubscriptionHandler;
use Payum\Stripe\Handler\JsSavePaymentMethodHandler;
use Payum\Stripe\Handler\SyncSubscriptionHandler;

/**
 * Takes the payment on a page of the merchant's own site, with Stripe's Payment Element.
 */
final class StripeJsGateway extends AbstractStripeGateway
{
    public function name(): string
    {
        return 'Stripe.js';
    }

    public function configClass(): string
    {
        return StripeJsConfig::class;
    }

    public function handlers(): array
    {
        return [
            JsCaptureHandler::class,
            JsAuthorizeHandler::class,
            JsSavePaymentMethodHandler::class,
            DeletePaymentMethodHandler::class,
            JsCreateSubscriptionHandler::class,
            CancelSubscriptionHandler::class,
            SyncSubscriptionHandler::class,
            ...parent::handlers(),
        ];
    }

    public function capabilities(): array
    {
        return [
            Capability::PartialCapture,
            Capability::StoredPaymentMethods,
            Capability::Recurring,
            Capability::CancelAtPeriodEnd,
            ...parent::capabilities(),
        ];
    }
}
