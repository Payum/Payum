<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\RefundCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\RefundHandlerInterface;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\RefundResult;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;
use Stripe\Refund;
use function sprintf;

final class RefundHandler implements RefundHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    public function handle(RefundCommand $command, Context $context): RefundResult
    {
        $state = $context->state();
        $intentId = StripeState::intentId($state);
        $chargeId = StripeState::legacyChargeId($state);

        if (null === $intentId && null === $chargeId) {
            $invoiceId = StripeState::invoiceId($state);

            throw new LogicException(null === $invoiceId ? 'There is nothing to refund: this payment has not been taken by Stripe.' : sprintf('There is nothing to refund: the invoice %s was paid without a Stripe charge, such as outside Stripe. Return the money the way it was paid.', $invoiceId));
        }

        $params = null === $intentId ? [
            'charge' => $chargeId,
        ] : [
            'payment_intent' => $intentId,
        ];

        // Without an amount Stripe refunds whatever is left.
        if (null !== $command->amount) {
            $params['amount'] = $command->amount;
        }

        try {
            $refund = $this->api->refund($params, $context->idempotencyKey());
        } catch (ApiErrorException $e) {
            return RefundResult::failed(StripeFailure::fromException($e));
        }

        if (Refund::STATUS_FAILED === $refund->status || Refund::STATUS_CANCELED === $refund->status) {
            return RefundResult::failed(StripeFailure::create($refund->failure_reason ?? $refund->status, null, null), raw: $refund->toArray());
        }

        if (Refund::STATUS_SUCCEEDED !== $refund->status) {
            return RefundResult::accepted($refund->id, $refund->toArray());
        }

        if (null !== $intentId) {
            StripeState::writeIntent($state, $this->api->retrieveIntent($intentId), $context->payment()?->getTotalAmount(), $context->payment()?->getCurrencyCode());
            $partial = PaymentStatus::PartiallyRefunded === StripeState::status($state);
        } else {
            $charge = $this->api->retrieveCharge((string) $chargeId);
            $state->replace($charge->toArray());
            $partial = ! $charge->refunded;
        }

        return $partial
            ? RefundResult::partiallyRefunded($refund->id, $refund->amount, $refund->toArray())
            : RefundResult::refunded($refund->id, $refund->amount, $refund->toArray());
    }
}
