<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeCheckoutSessions;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;

final class CheckoutCaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripeCheckoutSessions $sessions,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        try {
            $outcome = $this->sessions->pay($context, StripePayments::CAPTURE);

            if ($outcome instanceof PaymentIntent && PaymentIntent::STATUS_REQUIRES_CAPTURE === $outcome->status) {
                return $this->captureAuthorized($context, $outcome);
            }
        } catch (ApiErrorException $e) {
            return CaptureResult::failed(StripeFailure::fromException($e));
        }

        return match (true) {
            $outcome instanceof Redirect => CaptureResult::pending($outcome),
            $outcome instanceof PaymentIntent => $this->payments->captureResult($context, $outcome),
            default => new CaptureResult(StripeState::status($context->state()), transactionId: StripeState::legacyChargeId($context->state())),
        };
    }

    /**
     * @throws ApiErrorException
     */
    private function captureAuthorized(Context $context, PaymentIntent $authorized): CaptureResult
    {
        $amount = $context->amount() ?? throw new LogicException('Stripe needs an amount and a currency to capture a payment.');
        $intent = $this->api->captureIntent($authorized->id, (int) $amount->getAmount(), $context->idempotencyKey());
        StripeState::writeIntent($context->state(), $intent);

        return PaymentIntent::STATUS_PROCESSING === $intent->status
            ? CaptureResult::accepted($intent->id)
            : $this->payments->captureResult($context, $intent);
    }
}
