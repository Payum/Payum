<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\SyncSubscriptionCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\SyncSubscriptionHandlerInterface;
use Payum\Core\Result\SubscriptionResult;
use Payum\Stripe\StripeSubscriptions;

/**
 * Works for every Stripe gateway, however the customer paid.
 */
final class SyncSubscriptionHandler implements SyncSubscriptionHandlerInterface
{
    public function __construct(
        private readonly StripeSubscriptions $subscriptions,
    ) {
    }

    public function handle(SyncSubscriptionCommand $command, Context $context): SubscriptionResult
    {
        $id = StripeSubscriptions::id($command->subscription())
            ?? throw new LogicException('There is nothing to read: this subscription was not created at Stripe.');

        return SubscriptionResult::updated(StripeSubscriptions::details($this->subscriptions->retrieve($id)));
    }
}
