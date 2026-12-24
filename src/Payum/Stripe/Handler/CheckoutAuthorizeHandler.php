<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Handler\AuthorizeHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\AuthorizeResult;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Stripe\StripeCheckoutSessions;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;

final class CheckoutAuthorizeHandler implements AuthorizeHandlerInterface
{
    public function __construct(
        private readonly StripeCheckoutSessions $sessions,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(AuthorizeCommand $command, Context $context): AuthorizeResult
    {
        try {
            $outcome = $this->sessions->pay($context, StripePayments::AUTHORIZE);
        } catch (ApiErrorException $e) {
            return AuthorizeResult::failed(StripeFailure::fromException($e));
        }

        return match (true) {
            $outcome instanceof Redirect => AuthorizeResult::pending($outcome),
            $outcome instanceof PaymentIntent => $this->payments->authorizeResult($context, $outcome),
            default => new AuthorizeResult(StripeState::status($context->state()), transactionId: StripeState::legacyChargeId($context->state())),
        };
    }
}
