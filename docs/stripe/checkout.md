# Take payments with Stripe Checkout

Stripe Checkout is a payment page that Stripe hosts. Your customer goes to Stripe, pays there with a card,
a wallet or a local payment method, and comes back to your site. Card details never reach your server, and
Stripe runs 3-D Secure (the check where the bank asks the customer to confirm) when the card needs it.

This page assumes you have read [Get started](../get-it-started.md). It shows only what changes for Stripe
Checkout.

## Install the package

Install the gateway with [Composer](https://getcomposer.org/):

```bash
composer require payum/stripe
```

## Register the gateway

Register the gateway in `config.php` with your API keys, which are in the
[Stripe Dashboard](https://dashboard.stripe.com/apikeys):

```php
<?php
// config.php

use Payum\Core\Model\Payment;
use Payum\Core\PayumBuilder;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Stripe\StripeCheckoutConfig;

require __DIR__.'/vendor/autoload.php';

$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
    ->registerGateway('stripe', new StripeCheckoutConfig(
        publishableKey: getenv('STRIPE_PUBLISHABLE_KEY'),
        secretKey: getenv('STRIPE_SECRET_KEY'),
        webhookSecret: getenv('STRIPE_WEBHOOK_SECRET') ?: null,
    ))
    ->getPayum();
```

Use the keys that start with `pk_test_` and `sk_test_` until you go live. The webhook secret can wait until
you [receive webhooks](#receive-webhooks).

## Take a payment

In `prepare.php`, pass the gateway's name to `prepare()`:

```php
<?php
// prepare.php

use Payum\Core\Model\Payment;

require __DIR__.'/config.php';

$payment = new Payment();
$payment->setNumber(uniqid());
$payment->setCurrencyCode('EUR');
$payment->setTotalAmount(1000);
$payment->setDescription('Order 1001');
$payment->setClientEmail('customer@example.com');

$captureToken = $payum->prepare('stripe', $payment);

header('Location: '.$captureToken->getTargetUrl());
```

The customer sees the description as the name of the product, and the email address is filled in for them.
`capture.php` and `done.php` stay as they are in Get started.

In test mode, pay with the card number `4242 4242 4242 4242`, any future expiry date and any CVC.

## What the customer can do on Stripe's page

The status that Payum records on the payment depends on how the customer leaves the page:

| What happens | Status |
| :--- | :--- |
| The customer pays. | `Captured` |
| The customer pays with a method that takes days to clear, such as a bank debit. | `Pending`, then `Captured` or `Failed` |
| The card is declined. The customer stays on the page and can try another one. | `Pending` |
| The customer goes back to your site with the page's back link. | `Canceled` |
| The customer closes the browser. | `Pending`, then `Expired` after 24 hours |

The changes after "then" arrive by webhook, so you need to set webhooks up to see them.

To let the customer try again, send them to the capture URL again. If Stripe's page is still open, they
return to it. If it expired, was canceled by the customer or ended in a failed payment, the gateway opens a
new one.

{% hint style="warning" %}
Do not read the result of a payment from the URL the customer comes back on. Anyone can type that URL. The
gateway asks Stripe what happened, and Payum records the answer on the payment.
{% endhint %}

## Receive webhooks

A webhook is a message Stripe sends to your server when a payment changes. You need webhooks for payments
that clear later, for customers who pay and never come back to your site, and for disputes.

Create a script for them:

```php
<?php
// webhooks/stripe.php

require dirname(__DIR__).'/config.php';

$payum->webhook('stripe')->send();
```

Then add an endpoint with the URL of that script in the
[Stripe Dashboard](https://dashboard.stripe.com/webhooks), and select these events:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `checkout.session.async_payment_failed`
- `checkout.session.expired`
- `payment_intent.succeeded`
- `payment_intent.canceled`
- `charge.refunded`
- `charge.dispute.created`
- `charge.dispute.closed`

Copy the endpoint's signing secret, which starts with `whsec_`, into the `webhookSecret` argument. The
gateway answers `400` to a message that was not signed with it.

Payum has to remember which payment each message is about. By default it forgets at the end of each request,
so keep the references in your database, as
[Payment notifications](../instant-payment-notification.md#keep-the-references-in-a-database) shows.

## Reserve the money and take it later

Authorize a payment to reserve the amount on the customer's card, and capture it when the order ships. Create
an authorize token in `prepare.php` in place of `prepare()`:

```php
use Payum\Core\Model\Payment;
use Payum\Core\Security\TokenPurpose;

$payum->getStorage(Payment::class)->update($payment);

$authorizeToken = $payum->getTokenIssuer()->create(TokenPurpose::Authorize, 'stripe', $payment, 'done.php');

header('Location: '.$authorizeToken->getTargetUrl());
```

[Payment operations](../payment-operations.md#authorize-now-capture-later) shows the `authorize.php` script
behind this URL. Stripe's page then offers only payment methods that can reserve money.

Capture the payment from your own code, in full or in part:

```php
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Model\Payment;

$result = $payum->getGateway('stripe')->execute(CaptureCommand::forPayment($payment, 600));

$payum->getStorage(Payment::class)->update($payment);
```

Leave the amount out to capture everything. You can capture once: after a partial capture Stripe releases the
rest, and the payment becomes `PartiallyCaptured`. An authorization runs out after some days, so check
[how long Stripe holds the money](https://docs.stripe.com/payments/place-a-hold-on-a-payment-method).

## Refund or cancel

Refunds and cancellations need no customer and work the same as for any gateway:

```php
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\RefundCommand;

$gateway = $payum->getGateway('stripe');

$gateway->execute(RefundCommand::forPayment($payment, 250));
$gateway->execute(CancelCommand::forPayment($otherPayment));
```

`CancelCommand` releases an authorized payment. For a payment the customer has not made yet, it closes
Stripe's page, and the link you sent them no longer takes a payment.

## Save a card and charge it later

Link a customer and an empty `StoredPaymentMethod` to the payment. Stripe then saves the payment method while
the customer pays:

```php
use Payum\Core\Model\Customer;
use Payum\Core\Model\StoredPaymentMethod;

$customer = new Customer();
$customer->setCustomerId('customer-42');
$customer->setEmail('customer@example.com');
$payum->getStorage(Customer::class)->update($customer);

$method = new StoredPaymentMethod();
$method->setGatewayName('stripe');
$method->setCustomer($customer);
$payum->getStorage(StoredPaymentMethod::class)->update($method);

$payment->setCustomer($customer);
$payment->setStoredPaymentMethod($method);
```

A later payment linked to the same method charges it at once, without Stripe's page.
[Save a payment method and charge it later](../stored-payment-methods.md) has the complete scripts, and also
shows how to save a method without taking a payment. Without a payment, the gateway saves cards only.

If the bank refuses a charge because the customer has to confirm it, the result's failure reason is
`AuthenticationRequired`. Ask the customer to come back, and send them to a capture URL for the payment. The
gateway takes them to their bank and back.

## Upgrade from the 1.x gateway

The 1.x factory still works in Payum 2 and is removed in 3.0:

```php
$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->addGateway('stripe', [
        'factory' => 'stripe_checkout',
        'publishable_key' => 'pk_test_...',
        'secret_key' => 'sk_test_...',
    ])
    ->getPayum();
```

It opens Stripe's old card popup on a page of your site, which cannot run 3-D Secure. Replace it with
`registerGateway()` and keep the gateway's name, so that existing tokens and payments still find it. The new
gateway reads payments made by the old one and can refund them.
[The upgrade notes](https://github.com/Payum/Payum/blob/2.x/UPGRADE.md) list what changes.

## Supporting Payum

Payum is an MIT-licensed open source project. Its development is paid for by the community and our
customers. If you would like to join them, [become a sponsor](https://github.com/sponsors/payum).
