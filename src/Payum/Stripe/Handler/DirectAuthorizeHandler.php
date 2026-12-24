<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Handler\AuthorizeHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\AuthorizeResult;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Stripe\StripeDirectCharge;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;

final class DirectAuthorizeHandler implements AuthorizeHandlerInterface
{
    public function __construct(
        private readonly StripeDirectCharge $charge,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(AuthorizeCommand $command, Context $context): AuthorizeResult
    {
        $charged = StripeDirectCharge::legacyStatus($context);

        if ($charged instanceof PaymentStatus) {
            return new AuthorizeResult($charged, transactionId: StripeState::legacyChargeId($context->state()));
        }

        try {
            $intent = $this->charge->intent($command, $context);

            return $intent instanceof RenderTemplate
                ? AuthorizeResult::pending($intent)
                : $this->payments->authorizeResult($context, $intent);
        } catch (ApiErrorException $e) {
            return AuthorizeResult::failed(StripeFailure::fromException($e));
        }
    }
}
