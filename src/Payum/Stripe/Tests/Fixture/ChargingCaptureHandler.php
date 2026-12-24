<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests\Fixture;

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CaptureResult;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePayments;
use Stripe\Exception\ApiErrorException;

final class ChargingCaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        try {
            return $this->payments->captureResult($context, $this->payments->charge(
                $context,
                StripePayments::CAPTURE,
                true === $context->storedCredential()?->isFirst ? 'pm_new' : null,
            ));
        } catch (ApiErrorException $e) {
            return CaptureResult::failed(StripeFailure::fromException($e));
        }
    }
}
