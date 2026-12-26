<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\CancelCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\CancelHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CancelResult;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;

final class CancelHandler implements CancelHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    public function handle(CancelCommand $command, Context $context): CancelResult
    {
        $state = $context->state();
        $intentId = StripeState::intentId($state);

        if (null === $intentId) {
            throw new LogicException('There is nothing to cancel: this payment has no Stripe PaymentIntent.');
        }

        // Whatever was going to follow, the merchant ends the payment here.
        StripeState::writeRestart($state, null);

        try {
            $intent = $this->api->cancelIntent($intentId, $context->idempotencyKey());
        } catch (ApiErrorException $e) {
            return CancelResult::failed(StripeFailure::fromException($e));
        }

        StripeState::writeIntent($state, $intent);

        return CancelResult::canceled($intent->id);
    }
}
