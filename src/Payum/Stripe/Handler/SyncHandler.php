<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\SyncCommand;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\SyncHandlerInterface;
use Payum\Core\Result\SyncResult;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeState;

final class SyncHandler implements SyncHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    public function handle(SyncCommand $command, Context $context): SyncResult
    {
        $state = $context->state();
        $intentId = StripeState::intentId($state);
        $chargeId = StripeState::legacyChargeId($state);

        if (null !== $intentId) {
            StripeState::writeIntent($state, $this->api->retrieveIntent($intentId), $context->payment()?->getTotalAmount(), $context->payment()?->getCurrencyCode());
        } elseif (null !== $chargeId) {
            $state->replace($this->api->retrieveCharge($chargeId)->toArray());
        }

        return SyncResult::synced(StripeState::status($state), $intentId ?? $chargeId);
    }
}
