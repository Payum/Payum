<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\CancelSubscriptionCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\CancelSubscriptionHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\SubscriptionResult;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeSubscriptions;
use Stripe\Exception\ApiErrorException;

/**
 * Works for every Stripe gateway, however the customer paid.
 */
final class CancelSubscriptionHandler implements CancelSubscriptionHandlerInterface
{
    public function __construct(
        private readonly StripeSubscriptions $subscriptions,
    ) {
    }

    public function handle(CancelSubscriptionCommand $command, Context $context): SubscriptionResult
    {
        $id = StripeSubscriptions::id($command->subscription())
            ?? throw new LogicException('There is nothing to cancel: this subscription was not created at Stripe.');

        try {
            $subscription = $this->subscriptions->cancel($id, $command->atPeriodEnd, $context->idempotencyKey());
        } catch (ApiErrorException $e) {
            return SubscriptionResult::failed(StripeFailure::fromException($e));
        }

        return SubscriptionResult::updated(StripeSubscriptions::details($subscription));
    }
}
