<?php

namespace Payum\Stripe;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Stripe\Action\Api\CreateTokenForCreditCardAction;
use Payum\Stripe\Action\Api\ObtainTokenForCreditCardAction;

/**
 * @deprecated since 2.0, removed in 3.0. Register a StripeDirectConfig with PayumBuilder::registerGateway() instead.
 */
class StripeDirectGatewayFactory extends StripeCheckoutGatewayFactory
{
    protected function populateConfig(ArrayObject $config): void
    {
        trigger_deprecation(
            'payum/stripe',
            '2.0.0',
            '%s is deprecated and will be removed in 3.0. Register %s with PayumBuilder::registerGateway() instead.',
            self::class,
            StripeDirectConfig::class,
        );

        $config->defaults([
            'payum.factory_name' => 'stripe_direct',
            'payum.factory_title' => 'Stripe Direct',

            'payum.action.obtain_token' => new ObtainTokenForCreditCardAction(),
            'payum.action.create_token_for_credit_card' => new CreateTokenForCreditCardAction(),
        ]);

        parent::populateConfig($config);
    }
}
