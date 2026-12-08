# Save a payment method and charge it later

A stored payment method is a card or a mandate the provider keeps for you, so you can charge the customer
again without asking for the details. This page sets it up in a Symfony application.
[Save a payment method and charge it later](../stored-payment-methods.md) explains the statuses, charges
the customer is not present for, and what Payum leaves to you.

Check first that your gateway can do it:

```php
use Payum\Core\Gateway\Capability;

$capabilities = $payum->getGateway('acme')->capabilities();

$canSave = in_array(Capability::StoredPaymentMethods, $capabilities, true);
$canChargeLater = in_array(Capability::Recurring, $capabilities, true);
```

## Store customers and methods

Create entities for the customer and the method, and link your payment to both, as
[Store customers and payment methods](storages.md#store-customers-and-payment-methods) shows. Then
register a storage for each:

```yaml
# config/packages/payum.yaml
payum:
    storages:
        App\Entity\Payment: { doctrine: orm }
        App\Entity\Customer: { doctrine: orm }
        App\Entity\StoredPaymentMethod: { doctrine: orm }
```

Your `User` entity can be the customer: implement `Payum\Core\Model\CustomerInterface` on it and register
the storage for `App\Entity\User` instead.

## Save the method during the first payment

Create a method with no reference, link it to the payment, and take the payment as usual. When the
provider confirms the payment, Payum writes the provider's reference and the `Active` status onto the
method and saves it:

```php
<?php
// src/Controller/CheckoutController.php

namespace App\Controller;

use App\Entity\Payment;
use App\Entity\StoredPaymentMethod;
use Payum\Core\Payum;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

class CheckoutController extends AbstractController
{
    #[Route('/checkout', name: 'app_checkout')]
    public function checkout(Payum $payum): RedirectResponse
    {
        $customer = $this->getUser();

        $method = new StoredPaymentMethod();
        $method->setGatewayName('acme');
        $method->setCustomer($customer);
        $payum->getStorage(StoredPaymentMethod::class)->update($method);

        $payment = new Payment();
        $payment->setNumber(uniqid());
        $payment->setCurrencyCode('EUR');
        $payment->setTotalAmount(1000);
        $payment->setCustomer($customer);
        $payment->setStoredPaymentMethod($method);

        return $this->redirect($payum->prepare('acme', $payment, 'app_payment_done')->getTargetUrl());
    }
}
```

In your done action, `$payum->done($request)->getStoredPaymentMethod()` returns the method. Its status
is `StoredPaymentMethodStatus::Active` once the provider saved it.

## Save a method without taking a payment

To save a card before the first charge, such as at the start of a free trial, create a
`SavePaymentMethod` token. The bundle's `/payment/save-method/{payum_token}` route runs the gateway, which
may send the customer to their bank to confirm, and then redirects to your route:

```php
use App\Entity\StoredPaymentMethod;
use Payum\Core\Result\StoredPaymentMethodStatus;
use Payum\Core\Security\TokenIssuerInterface;
use Payum\Core\Security\TokenPurpose;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Route('/account/cards/new', name: 'app_card_new')]
public function newCard(Payum $payum, TokenIssuerInterface $tokens): RedirectResponse
{
    $method = new StoredPaymentMethod();
    $method->setGatewayName('acme');
    $method->setCustomer($this->getUser());
    $payum->getStorage(StoredPaymentMethod::class)->update($method);

    $token = $tokens->create(TokenPurpose::SavePaymentMethod, 'acme', $method, 'app_card_saved');

    return $this->redirect($token->getTargetUrl());
}

#[Route('/account/cards/saved', name: 'app_card_saved')]
public function cardSaved(Request $request, Payum $payum): Response
{
    $token = $payum->getHttpRequestVerifier()->verify($request);
    $payum->getHttpRequestVerifier()->invalidate($token);

    $identity = $token->getDetails();
    $method = $payum->getStorage($identity->getClass())->find($identity);

    if (StoredPaymentMethodStatus::Active === $method->getStatus()) {
        $this->addFlash('success', 'Your card is saved.');
    }

    return $this->redirectToRoute('app_account');
}
```

Some methods, such as a direct debit mandate, stay `Pending` until the provider's webhook confirms them.
Set up [webhooks](webhooks.md) to receive it.

## Charge a saved method

Charge the customer while they are not there, for example from a console command, by capturing a payment
that carries the method. Save the payment first:

```php
use App\Entity\Payment;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Result\StoredPaymentMethodStatus;

if (StoredPaymentMethodStatus::Active !== $method->getStatus()) {
    // ask the customer for a new payment method
    return;
}

$payment = new Payment();
$payment->setNumber(uniqid());
$payment->setCurrencyCode('EUR');
$payment->setTotalAmount(1000);
$payment->setCustomer($method->getCustomer());
$payment->setStoredPaymentMethod($method);
$payum->getStorage(Payment::class)->update($payment);

$result = $payum->getGateway($method->getGatewayName())->execute(CaptureCommand::forPayment($payment));
```

Use the gateway the method was saved with. [Charge a saved method](../stored-payment-methods.md#charge-a-saved-method)
covers declines and charges the customer starts.

## Delete a saved method

```php
use Payum\Core\Command\DeletePaymentMethodCommand;

$payum->getGateway($method->getGatewayName())->execute(DeletePaymentMethodCommand::forMethod($method));
```

Payum marks the method `Revoked` and saves it. Keep the record: payments made with it still point at it.

## Know when a method changes

Payum dispatches `Payum\Core\Event\PaymentMethodStatusChanged` when a method is saved, deleted, expires or
is cancelled by the bank. Listen to it like any Symfony event:

```php
<?php
// src/EventListener/AskForNewCardListener.php

namespace App\EventListener;

use Payum\Core\Event\PaymentMethodStatusChanged;
use Payum\Core\Result\StoredPaymentMethodStatus;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class AskForNewCardListener
{
    public function __invoke(PaymentMethodStatusChanged $event): void
    {
        if (StoredPaymentMethodStatus::Expired === $event->to || StoredPaymentMethodStatus::Revoked === $event->to) {
            // email $event->method->getCustomer()
        }
    }
}
```

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
