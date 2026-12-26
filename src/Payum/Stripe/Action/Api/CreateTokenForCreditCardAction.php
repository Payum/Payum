<?php

namespace Payum\Stripe\Action\Api;

use Payum\Core\Action\ActionInterface;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\GatewayAwareInterface;
use Payum\Core\GatewayAwareTrait;
use Payum\Core\Model\CreditCardInterface;
use Payum\Core\Security\SensitiveValue;
use Payum\Stripe\Request\Api\CreateToken;
use Payum\Stripe\Request\Api\CreateTokenForCreditCard;

class CreateTokenForCreditCardAction implements ActionInterface, GatewayAwareInterface
{
    use GatewayAwareTrait;

    public function execute($request): void
    {
        /** @var CreateTokenForCreditCard $request */
        RequestNotSupportedException::assertSupports($this, $request);

        /** @var CreditCardInterface $card */
        $card = $request->getModel();

        $token = ArrayObject::ensureArrayObject($request->getToken());
        $token['card'] = SensitiveValue::ensureSensitive(array_filter([
            'number' => $card->getNumber(),
            'exp_month' => $card->getExpireAt()->format('m'),
            'exp_year' => $card->getExpireAt()->format('Y'),
            'cvc' => $card->getSecurityCode(),
        ]));

        $this->gateway->execute(new CreateToken($token));

        $request->setToken($token->toUnsafeArray());
    }

    public function supports($request)
    {
        return $request instanceof CreateTokenForCreditCard &&
            $request->getModel() instanceof CreditCardInterface
        ;
    }
}
