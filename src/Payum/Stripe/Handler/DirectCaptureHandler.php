<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Stripe\StripeDirectCharge;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;

final class DirectCaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly StripeDirectCharge $charge,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        $charged = StripeDirectCharge::legacyStatus($context);

        if (PaymentStatus::Authorized === $charged) {
            throw new LogicException('This payment was authorized by a Payum 1.x gateway. Capture it in the Stripe Dashboard, then sync the payment.');
        }

        if ($charged instanceof PaymentStatus) {
            return new CaptureResult($charged, transactionId: StripeState::legacyChargeId($context->state()));
        }

        try {
            $intent = $this->charge->intent($command, $context);

            return $intent instanceof RenderTemplate
                ? CaptureResult::pending($intent)
                : $this->payments->captureResult($context, $intent);
        } catch (ApiErrorException $e) {
            return CaptureResult::failed(StripeFailure::fromException($e));
        }
    }
}
