<?php

namespace Payum\Stripe\Action\Api;

use ArrayAccess;
use Payum\Core\Action\ActionInterface;
use Payum\Core\ApiAwareInterface;
use Payum\Core\ApiAwareTrait;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\GatewayAwareInterface;
use Payum\Core\GatewayAwareTrait;
use Payum\Stripe\Keys;
use Payum\Stripe\LegacyApi;
use Payum\Stripe\Request\Api\CreateCustomer;
use Stripe\Customer;

/**
 * @param Keys $keys
 * @param Keys $api
 */
class CreateCustomerAction implements ActionInterface, ApiAwareInterface, GatewayAwareInterface
{
    use ApiAwareTrait {
        setApi as _setApi;
    }
    use GatewayAwareTrait;

    /**
     * @deprecated since 2.0.0, will be removed in 3.0. Use $this->api
     *
     * @var Keys
     */
    protected $keys;

    public function __construct()
    {
        $this->apiClass = Keys::class;
    }

    public function setApi($api): void
    {
        $this->_setApi($api);

        // BC. will be removed in 3.0
        $this->keys = $this->api;
    }

    public function execute($request): void
    {
        /** @var CreateCustomer $request */
        RequestNotSupportedException::assertSupports($this, $request);

        $model = ArrayObject::ensureArrayObject($request->getModel());

        LegacyApi::send($this->api, $model, Customer::create(...));
    }

    public function supports($request)
    {
        return $request instanceof CreateCustomer &&
            $request->getModel() instanceof ArrayAccess
        ;
    }
}
