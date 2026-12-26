<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\DeletePaymentMethodCommand;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\DeletePaymentMethodHandlerInterface;
use Payum\Core\Result\DeletePaymentMethodResult;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;

final class DeletePaymentMethodHandler implements DeletePaymentMethodHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    public function handle(DeletePaymentMethodCommand $command, Context $context): DeletePaymentMethodResult
    {
        $reference = $command->method()->getReference();

        if (null === $reference) {
            return DeletePaymentMethodResult::deleted();
        }

        try {
            $this->api->client()->paymentMethods->detach($reference, null, StripeApi::options($context->idempotencyKey()));
        } catch (ApiErrorException $e) {
            if (ErrorObject::CODE_RESOURCE_MISSING !== $e->getStripeCode()) {
                return DeletePaymentMethodResult::failed(StripeFailure::fromException($e));
            }
        }

        return DeletePaymentMethodResult::deleted();
    }
}
