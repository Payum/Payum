# Stripe Direct

Stripe Direct charges a payment method from your server. Use it when you already have one: a card that
Stripe.js turned into a reference in the browser, or a card you saved earlier.

If you want the payment page made for you, use [Stripe Checkout](checkout.md) or [Stripe.js](js.md) instead.

{% hint style="danger" %}
Do not build a form that sends card numbers to your own server. Handling them can put more than 300 PCI DSS
security controls on you, and Stripe has to enable raw card data on your account first. Collect the card
with Stripe.js, as below. [Raw capture](raw-capture.md) says what the alternative takes.
{% endhint %}

## Install

```bash
composer require payum/stripe symfony/http-foundation php-http/guzzle7-adapter
```

## Configure

Register the gateway with your keys from the [Stripe Dashboard](https://dashboard.stripe.com/apikeys):

```php
<?php
// config.php

use Payum\Core\Model\Payment;
use Payum\Core\PayumBuilder;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Stripe\StripeDirectConfig;

require __DIR__.'/vendor/autoload.php';

$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
    ->registerGateway('stripe', new StripeDirectConfig(
        publishableKey: 'pk_test_…',
        secretKey: 'sk_test_…',
    ))
    ->getPayum();
```

| Option | What it is |
| :--- | :--- |
| `publishableKey` | The key the browser uses, `pk_…`. |
| `secretKey` | The key your server uses, `sk_…`. Keep it out of your code repository. |
| `webhookSecret` | The signing secret of your webhook endpoint, `whsec_…`. Leave it out until you [receive webhooks](#receive-webhooks). |
| `cardForm` | `true` shows Payum's own card form when there is nothing to charge. Off by default, because it sends card numbers to your server. Read [Raw capture](raw-capture.md) before you turn it on. |

Then copy the `respond()` function from [Payment operations](../payment-operations.md#act-on-the-next-action) into
`config.php`. The scripts below use it.

## Take a payment

Create the payment and show a card field. The field is an iframe that belongs to Stripe, so the card
number never reaches your page or your server. Your form only posts the reference Stripe gives back:

```php
<?php
// prepare.php

use Payum\Core\Model\Payment;

require __DIR__.'/config.php';

$payment = $payum->getStorage(Payment::class)->create();
$payment->setNumber(uniqid());
$payment->setCurrencyCode('EUR');
$payment->setTotalAmount(1234); // 12.34 EUR
$payment->setDescription('Order 42');

$token = $payum->prepare('stripe', $payment, 'done.php');
?>
<form id="pay" method="post" action="<?= htmlspecialchars($token->getTargetUrl()) ?>">
    <div id="card"></div>
    <p id="error" role="alert"></p>
    <input type="hidden" name="payment_method">
    <button>Pay 12.34 EUR</button>
</form>

<script src="https://js.stripe.com/v3/"></script>
<script>
    const stripe = Stripe('pk_test_…');
    const card = stripe.elements().create('card');
    const form = document.getElementById('pay');

    card.mount('#card');

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        const {paymentMethod, error} = await stripe.createPaymentMethod({type: 'card', card});

        if (error) {
            document.getElementById('error').textContent = error.message;
            return;
        }

        form.elements.payment_method.value = paymentMethod.id;
        form.submit();
    });
</script>
```

The form posts to `capture.php`, which passes the reference to the gateway:

```php
<?php
// capture.php

use GuzzleHttp\Psr7\ServerRequest;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\PaymentMethod\TokenizedMethod;

require __DIR__.'/config.php';

$request = ServerRequest::fromGlobals();
$token = $payum->getHttpRequestVerifier()->verify($request);
$reference = $request->getParsedBody()['payment_method'] ?? null;

$result = $payum->getGateway($token->getGatewayName())->execute(CaptureCommand::forToken(
    $token,
    paymentMethod: $reference ? new TokenizedMethod($reference) : null,
));

respond($payum, $result, $token);
```

{% hint style="warning" %}
The first capture needs a reference or a saved card. Without one the gateway throws a
`Payum\Core\Exception\LogicException`, for example when a customer opens the capture URL before they entered a
card. Catch it and send them to your card page.
{% endhint %}

`done.php` is the same as in [Get started](../get-it-started.md).

### 3-D Secure

You have nothing to add. When the bank wants the customer to confirm, `respond()` sends them to it. They
come back to `capture.php`, which runs again without a reference and reads the outcome from Stripe.

If you change the payment's amount or currency while the customer is with their bank, they are asked to
confirm the new amount when they come back. A customer who had already paid the old one leaves the payment
`PartiallyCaptured`, so you can ask for the rest or refund it.

The bank needs a page to send the customer back to. A payment you capture without a token, with
`CaptureCommand::forPayment()`, is declined with `FailureReason::AuthenticationRequired` when the bank asks
for a confirmation. Ask the customer to pay again on your site.

### When the card is declined

`$result->failure` says why. The payment can be tried again: call `prepare()` for the same payment and let
the customer enter another card.

## Try it

Use your test keys and one of [Stripe's test cards](https://docs.stripe.com/testing), with any future date
and any CVC:

| Number | What happens |
| :--- | :--- |
| `4242 4242 4242 4242` | The payment succeeds. |
| `4000 0000 0000 3220` | The customer has to pass 3-D Secure. |
| `4000 0000 0000 9995` | The card is declined for insufficient funds. |

## Authorize now, capture later

Run an `AuthorizeCommand` the same way to hold the money without taking it. Capture all of it later, or a
part, from your own code:

```php
<?php

use Payum\Core\Command\CaptureCommand;

$gateway = $payum->getGateway('stripe');
$result = $gateway->execute(CaptureCommand::forPayment($payment, 500, idempotencyKey: 'ship-42'));

$payum->getStorage($payment)->update($payment);
```

You can capture an authorization once. Capturing a part releases the rest, and the payment is then
`PartiallyCaptured`. Most card authorizations expire after 7 days, and the payment is then canceled. Run a
`CancelCommand` to release one earlier.

## Charge a saved card

Link the payment to a customer and a stored payment method before you capture it. The first payment saves
the card, and later ones charge it without the customer. Follow
[Save a payment method and charge it later](../stored-payment-methods.md) with your `stripe` gateway, and
pass the reference on the first capture as above.

A reference you pass on the command goes before the stored method.

## Refund a payment

Run a `RefundCommand`, for all of the payment or a part. See
[Payment operations](../payment-operations.md#refund-a-payment).

## Receive webhooks

A bank can take a while to answer, and a customer can close the page before they are back. Webhooks tell you
the outcome anyway. Follow [webhooks](../instant-payment-notification.md) to create the notify script, add
its URL as an endpoint in the [Stripe Dashboard](https://dashboard.stripe.com/webhooks) for the
`payment_intent.*` and `charge.*` events, and pass the endpoint's signing secret as `webhookSecret`.

## Payum 1.x

The `stripe_direct` factory still works and is removed in 3.0:

```php
<?php
// config.php

use Payum\Core\PayumBuilder;

require __DIR__.'/vendor/autoload.php';

$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->addGateway('stripe', [
        'factory' => 'stripe_direct',
        'publishable_key' => 'pk_test_…',
        'secret_key' => 'sk_test_…',
    ])
    ->getPayum();
```

It charges through Stripe's older Charges API and cannot run 3-D Secure, so a card whose bank asks for it is
declined. The [upgrade notes](https://github.com/Payum/Payum/blob/2.x/UPGRADE.md) show how to move to
`StripeDirectConfig`. The new gateway refunds and syncs the payments the old one made.

***

### Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
