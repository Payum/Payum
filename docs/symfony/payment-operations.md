# Payment operations

The bundle's routes run the steps the customer takes part in: capture, authorize and the pages a gateway
shows. Everything else, such as a refund from your back office, is a command you execute on the gateway
from your own code. This page shows both in a Symfony application. [Payment operations](../payment-operations.md)
explains each command and its result in full.

## Send the customer to a route

Every operation the customer takes part in starts with a token. Create one with
`Payum\Core\Security\TokenIssuerInterface`, which you can autowire, and redirect the customer to its URL.
The third argument is the route the customer lands on afterwards:

```php
<?php
// src/Controller/PaymentController.php

namespace App\Controller;

use App\Entity\Payment;
use Payum\Core\Payum;
use Payum\Core\Security\TokenIssuerInterface;
use Payum\Core\Security\TokenPurpose;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

class PaymentController extends AbstractController
{
    #[Route('/checkout/authorize', name: 'app_authorize')]
    public function authorize(Payum $payum, TokenIssuerInterface $tokens): RedirectResponse
    {
        $payment = new Payment();
        $payment->setNumber(uniqid());
        $payment->setCurrencyCode('EUR');
        $payment->setTotalAmount(1000);
        $payment->setGatewayName('offline');
        $payum->getStorage(Payment::class)->update($payment);

        $token = $tokens->create(TokenPurpose::Authorize, 'offline', $payment, 'app_payment_done');

        return $this->redirect($token->getTargetUrl());
    }
}
```

Save the payment before you create the token: the token records the payment's id. `$payum->prepare()` does
both for a capture, as [Get started](get-it-started.md) shows.

Each purpose points at one of the bundle's routes:

| Purpose | Route | Path |
| :--- | :--- | :--- |
| `Capture` | `payum_capture_do` | `/payment/capture/{payum_token}` |
| `Authorize` | `payum_authorize_do` | `/payment/authorize/{payum_token}` |
| `Refund` | `payum_refund_do` | `/payment/refund/{payum_token}` |
| `Payout` | `payum_payout_do` | `/payment/payout/{payum_token}` |
| `Notify` | `payum_notify_do` | `/payment/notify/{payum_token}` |
| `SavePaymentMethod` | `payum_save_payment_method_do` | `/payment/save-method/{payum_token}` |
| `CreateSubscription` | `payum_subscribe_do` | `/payment/subscribe/{payum_token}` |

The route runs the gateway, shows any page the gateway needs, and redirects the customer to your route
with a token of its own. Read the payment there with `$payum->done($request)`, as
[Purchase done action](purchase-done-action.md) shows. The status after an authorization is
`PaymentStatus::Authorized`.

To point a purpose at a route of your own, set its parameter, such as `payum.capture_path` or
`payum.create_subscription_path`, to the route name.

## Run a command from your code

Inject `Payum`, get the gateway the payment was made with, and execute a command. Payum records the new
status on the payment and saves it:

```php
<?php
// src/Controller/Admin/PaymentAdminController.php

namespace App\Controller\Admin;

use App\Entity\Payment;
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\RefundCommand;
use Payum\Core\GatewayInterface;
use Payum\Core\Payum;
use Payum\Core\Result\Result;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/payments/{id}')]
class PaymentAdminController extends AbstractController
{
    public function __construct(private readonly Payum $payum)
    {
    }

    #[Route('/capture', methods: ['POST'])]
    public function capture(Payment $payment): Response
    {
        return $this->respond($this->gateway($payment)->execute(CaptureCommand::forPayment($payment)));
    }

    #[Route('/refund', methods: ['POST'])]
    public function refund(Payment $payment): Response
    {
        // pass an amount in minor units, or a Money, to refund part of the payment
        return $this->respond($this->gateway($payment)->execute(RefundCommand::forPayment($payment, amount: 500)));
    }

    #[Route('/cancel', methods: ['POST'])]
    public function cancel(Payment $payment): Response
    {
        return $this->respond($this->gateway($payment)->execute(CancelCommand::forPayment($payment)));
    }

    private function gateway(Payment $payment): GatewayInterface
    {
        // the gateway the payment was made with, kept on your own entity
        return $this->payum->getGateway($payment->getGatewayName());
    }

    private function respond(Result $result): Response
    {
        if ($result->isFailed()) {
            return new Response('The provider refused: '.$result->failure?->reason->name, Response::HTTP_BAD_GATEWAY);
        }

        return new Response('Done: '.$result->status?->value);
    }
}
```

Payum's `Payment` does not record which gateway took it, so the examples on this page assume your `Payment`
entity has a `gatewayName` column with a getter and a setter. Set it when you create the token and use it
for every later command: a payment's references at one provider mean nothing to another.

| Command | What it does |
| :--- | :--- |
| `CaptureCommand::forPayment($payment)` | Takes the money of an authorized payment, or charges a saved payment method. |
| `AuthorizeCommand::forPayment($payment)` | Reserves the money without taking it. |
| `RefundCommand::forPayment($payment, $amount)` | Gives money back. Without an amount, all of it. |
| `CancelCommand::forPayment($payment)` | Releases an authorization the gateway has not captured. |
| `SyncCommand::forPayment($payment)` | Asks the provider for the current state. |
| `PayoutCommand::forPayout($payout)` | Sends money to someone. |

A decline is a result, not an exception: check `$result->isFailed()` and read `$result->failure`. An
exception means something broke, such as the provider being unreachable. When a command needs the customer,
for example a 3-D Secure check during a capture, `$result->next` says what to do. Send the customer to a
token route instead in that case. [Act on the next action](../payment-operations.md#act-on-the-next-action)
lists them.

Before you show a button, ask the gateway whether it can do the operation:

```php
use Payum\Core\Gateway\Capability;

$canRefund = in_array(Capability::Refund, $payum->getGateway('offline')->capabilities(), true);
```

## Retry safely

Give a command an idempotency key when it may be sent twice, such as a refund button an admin clicks
again after a timeout. A second command with the same key gets the first result, and the provider is not
asked again:

```php
$result = $gateway->execute(RefundCommand::forPayment($payment, idempotencyKey: 'refund-'.$payment->getId()));
```

Keep the records across requests with `payum.idempotency`, as
[Stop double captures](concurrency-and-idempotency.md) shows.

## Run commands from the console or a worker

A command needs no HTTP request, so you can execute it from a console command or a Messenger handler, for
example to sync pending payments every hour. Tokens created there still need an absolute URL. Set
Symfony's default URI so the router can build one:

```yaml
# config/packages/routing.yaml
framework:
    router:
        default_uri: 'https://example.com'
```

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
