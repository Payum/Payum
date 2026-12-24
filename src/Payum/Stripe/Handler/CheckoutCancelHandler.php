<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\CancelCommand;
use Payum\Core\Handler\CancelHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CancelResult;
use Payum\Stripe\StripeCheckoutSessions;
use Payum\Stripe\StripeState;
use Stripe\Checkout\Session;

final class CheckoutCancelHandler implements CancelHandlerInterface
{
    public function __construct(
        private readonly StripeCheckoutSessions $sessions,
        private readonly CancelHandler $payments,
    ) {
    }

    public function handle(CancelCommand $command, Context $context): CancelResult
    {
        $state = $context->state();

        if (StripeState::hasUnfinishedSession($state)) {
            $session = $this->sessions->expire($context, StripeState::BY_MERCHANT);

            if (Session::STATUS_EXPIRED === $session->status) {
                return CancelResult::canceled($session->id);
            }
        }

        return $this->payments->handle($command, $context);
    }
}
