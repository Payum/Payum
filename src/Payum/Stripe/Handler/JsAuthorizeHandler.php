<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Handler\AuthorizeHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\AuthorizeResult;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeJsPayments;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;

final class JsAuthorizeHandler implements AuthorizeHandlerInterface
{
    public function __construct(
        private readonly StripeJsPayments $js,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(AuthorizeCommand $command, Context $context): AuthorizeResult
    {
        $state = $context->state();
        $chargeId = StripeState::legacyChargeId($state);

        if (null !== $chargeId && null === StripeState::intentId($state) && PaymentStatus::Failed !== StripeState::status($state)) {
            return new AuthorizeResult(StripeState::status($state), transactionId: $chargeId);
        }

        try {
            $intent = $this->js->pay($context, StripePayments::AUTHORIZE);
        } catch (ApiErrorException $e) {
            return AuthorizeResult::failed(StripeFailure::fromException($e));
        }

        return $intent instanceof RenderTemplate ? AuthorizeResult::pending($intent) : $this->payments->authorizeResult($context, $intent);
    }
}
