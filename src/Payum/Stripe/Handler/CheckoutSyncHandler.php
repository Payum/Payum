<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\SyncCommand;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\SyncHandlerInterface;
use Payum\Core\Result\SyncResult;
use Payum\Stripe\StripeCheckoutSessions;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\PaymentIntent;

final class CheckoutSyncHandler implements SyncHandlerInterface
{
    public function __construct(
        private readonly StripeCheckoutSessions $sessions,
        private readonly StripePayments $payments,
        private readonly SyncHandler $sync,
    ) {
    }

    public function handle(SyncCommand $command, Context $context): SyncResult
    {
        $state = $context->state();

        if (! StripeState::hasUnfinishedSession($state)) {
            return $this->sync->handle($command, $context);
        }

        $intent = $this->sessions->read($context)->payment_intent ?? null;
        $result = SyncResult::synced(StripeState::status($state), StripeState::intentId($state));

        return $intent instanceof PaymentIntent ? $this->payments->withSavedMethod($result, $context, $intent) : $result;
    }
}
