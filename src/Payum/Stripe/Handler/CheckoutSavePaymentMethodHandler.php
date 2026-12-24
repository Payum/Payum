<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\SavePaymentMethodCommand;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\SavePaymentMethodHandlerInterface;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\SavePaymentMethodResult;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Stripe\StripeCheckoutSessions;
use Stripe\Checkout\Session;

final class CheckoutSavePaymentMethodHandler implements SavePaymentMethodHandlerInterface
{
    public function __construct(
        private readonly StripeCheckoutSessions $sessions,
    ) {
    }

    public function handle(SavePaymentMethodCommand $command, Context $context): SavePaymentMethodResult
    {
        $session = $this->sessions->resume($context);
        $method = $session instanceof Session ? StripeCheckoutSessions::savedMethod($session) : null;

        return match (true) {
            $method instanceof StoredPaymentMethodDetails => SavePaymentMethodResult::saved($method),
            Session::STATUS_OPEN === $session?->status => SavePaymentMethodResult::pending(new Redirect((string) $session->url)),
            null !== $session && $this->sessions->hasReturned($context) => SavePaymentMethodResult::failed(
                new Failure(FailureReason::Unknown, $session->status, 'The customer left without saving a payment method.'),
            ),
            default => SavePaymentMethodResult::pending($this->sessions->openSetup($context)),
        };
    }
}
