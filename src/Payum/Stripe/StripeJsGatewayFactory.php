<?php

namespace Payum\Stripe;

use Payum\Core\Bridge\Spl\ArrayObject;

/**
 * @deprecated since 2.0, removed in 3.0. Register a StripeJsConfig with PayumBuilder::registerGateway() instead.
 */
class StripeJsGatewayFactory extends StripeCheckoutGatewayFactory
{
    protected function populateConfig(ArrayObject $config): void
    {
        trigger_deprecation(
            'payum/stripe',
            '2.0.0',
            '%s is deprecated and will be removed in 3.0. Register %s with PayumBuilder::registerGateway() instead.',
            self::class,
            StripeJsConfig::class,
        );

        $config->defaults([
            'payum.factory_name' => 'stripe_js',
            'payum.factory_title' => 'Stripe.Js',

            'payum.template.obtain_token' => '@PayumStripe/Action/obtain_js_token.html.twig',
        ]);

        parent::populateConfig($config);
    }
}
