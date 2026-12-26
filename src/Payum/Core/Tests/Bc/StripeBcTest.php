<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Bc;

use Payum\Core\Action\AuthorizePaymentAction;
use Payum\Core\Action\CapturePaymentAction;
use Payum\Core\Action\ExecuteSameRequestWithModelDetailsAction;
use Payum\Core\Action\GetCurrencyAction;
use Payum\Core\Action\GetHttpRequestAction;
use Payum\Core\Action\GetTokenAction;
use Payum\Core\Action\PayoutPayoutAction;
use Payum\Core\Action\RenderTemplateAction;
use Payum\Stripe\Action\Api\CreateChargeAction;
use Payum\Stripe\Action\Api\CreateCustomerAction;
use Payum\Stripe\Action\Api\CreatePlanAction;
use Payum\Stripe\Action\Api\CreateSubscriptionAction;
use Payum\Stripe\Action\Api\CreateTokenAction;
use Payum\Stripe\Action\Api\CreateTokenForCreditCardAction;
use Payum\Stripe\Action\Api\ObtainTokenForCreditCardAction;
use Payum\Stripe\Action\CaptureAction;
use Payum\Stripe\Action\ConvertPaymentAction;
use Payum\Stripe\Action\GetCreditCardTokenAction;
use Payum\Stripe\Action\StatusAction;

final class StripeBcTest extends BcTestCase
{
    protected static function scenarios(): string
    {
        return 'stripe';
    }

    protected static function accepted(): array
    {
        return [
            // 1.x never registered the action that turns the customer's card into a token.
            'stripe_direct_select' => [
                0 => [
                    'actions' => [
                        GetHttpRequestAction::class,
                        CapturePaymentAction::class,
                        AuthorizePaymentAction::class,
                        PayoutPayoutAction::class,
                        ExecuteSameRequestWithModelDetailsAction::class,
                        RenderTemplateAction::class,
                        GetCurrencyAction::class,
                        GetTokenAction::class,
                        ObtainTokenForCreditCardAction::class,
                        CreateTokenForCreditCardAction::class,
                        CaptureAction::class,
                        ConvertPaymentAction::class,
                        StatusAction::class,
                        GetCreditCardTokenAction::class,
                        CreateChargeAction::class,
                        CreateCustomerAction::class,
                        CreatePlanAction::class,
                        CreateTokenAction::class,
                        CreateSubscriptionAction::class,
                    ],
                ],
            ],
        ];
    }
}
