<?php

declare(strict_types=1);

namespace Payum\Stripe\Action\Api;

use ArrayAccess;
use Payum\Core\Action\ActionInterface;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Stripe\Keys;
use Payum\Stripe\LegacyApi;
use Payum\Stripe\Request\Api\CreateCustomer;
use Payum\Stripe\Request\Api\CreatePlan;
use Payum\Stripe\Request\Api\CreateSubscription;
use Stripe\Customer;
use Stripe\Plan;
use Stripe\Subscription;

/**
 * Answers the 1.x requests an application executes itself, on a gateway built from handlers.
 *
 * @deprecated since 2.0, removed in 3.0. Use StripeApi::client() instead.
 */
final class SendApiRequestAction implements ActionInterface
{
    public function __construct(
        private readonly Keys $keys,
    ) {
    }

    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        LegacyApi::send($this->keys, ArrayObject::ensureArrayObject($request->getModel()), match (true) {
            $request instanceof CreateCustomer => Customer::create(...),
            $request instanceof CreatePlan => Plan::create(...),
            default => Subscription::create(...),
        });
    }

    public function supports($request): bool
    {
        return ($request instanceof CreateCustomer || $request instanceof CreatePlan || $request instanceof CreateSubscription)
            && $request->getModel() instanceof ArrayAccess;
    }
}
