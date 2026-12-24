<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeJsPayments;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;

final class JsCaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripeJsPayments $js,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        $state = $context->state();
        $chargeId = StripeState::legacyChargeId($state);

        if (null !== $chargeId && null === StripeState::intentId($state) && PaymentStatus::Failed !== StripeState::status($state)) {
            return new CaptureResult(StripeState::status($state), transactionId: $chargeId);
        }

        try {
            $intent = $this->js->pay($context, StripePayments::CAPTURE);

            if ($intent instanceof PaymentIntent && PaymentIntent::STATUS_REQUIRES_CAPTURE === $intent->status) {
                $intent = $this->api->captureIntent($intent->id, $command->amount, $context->idempotencyKey());
            }
        } catch (ApiErrorException $e) {
            return CaptureResult::failed(StripeFailure::fromException($e));
        }

        return $intent instanceof RenderTemplate ? CaptureResult::pending($intent) : $this->payments->captureResult($context, $intent);
    }
}
