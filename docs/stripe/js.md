# Stripe.js

With Stripe.js the customer pays on a page of your own site. The page shows Stripe's
[Payment Element](https://docs.stripe.com/payments/payment-element), a form with the payment methods you
turned on in the Stripe Dashboard. Card numbers go straight from the browser to Stripe and never reach your
server.

This page assumes you have read the main [get started](../get-it-started.md) guide. It shows only what
changes for Stripe.js.

## Install the package

Install the gateway, with an HTTP client for Payum, using [Composer](https://getcomposer.org/):

```bash
composer require payum/stripe php-http/guzzle7-adapter
```

## Register the gateway

Register the gateway in `config.php`, with a `StripeJsConfig` in place of the provider config:

```php
<?php
// config.php

use Payum\Core\Model\Payment;
use Payum\Core\PayumBuilder;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Stripe\StripeJsConfig;

require __DIR__.'/vendor/autoload.php';

$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
    ->registerGateway('stripe_js', new StripeJsConfig(
        publishableKey: getenv('STRIPE_PUBLISHABLE_KEY'),
        secretKey: getenv('STRIPE_SECRET_KEY'),
        webhookSecret: getenv('STRIPE_WEBHOOK_SECRET') ?: null,
    ))
    ->getPayum();
```

In `prepare.php`, pass `'stripe_js'` to `$payum->prepare()`. The other scripts stay as they are.

| Option | Where to find it |
| :--- | :--- |
| `publishableKey` | The key starting with `pk_`, under **API keys** in the Stripe Dashboard. |
| `secretKey` | The key starting with `sk_`, on the same page. Keep it out of your code and repository. |
| `webhookSecret` | The secret starting with `whsec_` of the webhook you add below. |

Use the `pk_test_` and `sk_test_` keys until you go live. Stripe lists
[test cards](https://docs.stripe.com/testing) to pay with.

## What the customer sees

1. `capture.php` shows the page with the Payment Element.
2. The customer pays. When their bank asks them to confirm, Stripe takes them there.
3. Stripe sends the customer back to `capture.php`, where Payum asks Stripe how the payment went and sends
   them on to `done.php`.

After a decline the customer sees the reason and can try again on the same page. Some payment methods, such
as bank debits and vouchers, take days. The payment is then `Pending` on `done.php`, and becomes `Captured`
when Stripe tells you with a webhook.

## Receive webhooks

A webhook is a message Stripe sends to your server when something changes. Always set it up: it is how you
hear about slow payment methods, about customers who close the tab after paying, and about refunds and
disputes.

Create a script that hands the message to Payum:

```php
<?php
// webhooks/stripe.php

require __DIR__.'/../config.php';

$payum->webhook('stripe_js')->send();
```

In the Stripe Dashboard, add a webhook that points at its public URL and copy its signing secret into
`webhookSecret`. Select these events:

* `payment_intent.succeeded`, `payment_intent.processing`, `payment_intent.payment_failed`,
  `payment_intent.canceled` and `payment_intent.amount_capturable_updated`
* `charge.refunded`, `charge.dispute.created` and `charge.dispute.closed`
* `setup_intent.succeeded`, when you save payment methods
* the events listed in [Subscription billing](subscription-billing.md#receive-the-renewals), when you use
  subscriptions

[Payment notifications](../instant-payment-notification.md#receive-webhooks-on-a-route-you-own) explains how
to receive webhooks in a framework, and the reference index you need in production.

## Authorize now, capture later

The gateway can hold the amount on the customer's card first.
[Authorize now, capture later](../payment-operations.md#authorize-now-capture-later) shows the scripts. When
you ship the order, capture all of it or only a part:

```php
<?php

use Payum\Core\Command\CaptureCommand;

$gateway = $payum->getGateway('stripe_js');

$result = $gateway->execute(CaptureCommand::forPayment($payment));

// or, in place of the full capture, 10.00 of the authorized amount
$result = $gateway->execute(CaptureCommand::forPayment($payment, 1000));

$payum->getStorage($payment::class)->update($payment);
```

You can capture an authorization once. Stripe releases what you did not take.

## Change the page

The page is the Twig template `@PayumStripe/payment_element.html.twig`. Put it inside your own layout with
`PayumBuilder::setLayout()`, or replace it with a template of your own, as
[Customize payment pages](../payment-pages.md) shows. The template has the blocks `payum_stripe_title` and
`payum_stripe_button` for its two texts.

A replacement gets these variables:

| Variable | What it holds |
| :--- | :--- |
| `publishableKey` | Your publishable key. |
| `clientSecret` | The secret the browser confirms this payment with. Do not log or store it. |
| `returnUrl` | Where Stripe must send the customer back to. |
| `mode` | `payment`, or `setup` when a payment method is saved without a payment. |
| `error` | Why the last attempt failed, or `null`. |

If your site sends a Content Security Policy, allow Stripe's domains, which
[Stripe lists](https://docs.stripe.com/security/guide#content-security-policy), and the inline script on
this page.

## Go further

* [Save a card and charge it later](store-card-and-use-later.md)
* [Subscription billing](subscription-billing.md)

## The 1.x gateway

{% hint style="warning" %}
The `stripe_js` factory is deprecated and will be removed in Payum 3.0. It takes a card token and creates a
charge, which cannot ask the customer's bank to confirm a payment, as banks in Europe often require.
{% endhint %}

Existing applications can keep using the factory until then:

```php
<?php
// config.php

use Payum\Core\PayumBuilder;

$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->addGateway('stripe_js', [
        'factory' => 'stripe_js',
        'publishable_key' => 'EDIT IT',
        'secret_key' => 'EDIT IT',
    ])
    ->getPayum();
```

To move to the new gateway, keep the gateway name and replace `addGateway()` with the `registerGateway()`
call above. Payments the 1.x gateway completed keep their status and can still be refunded. Capture payments
it only authorized before you switch.

***

### Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
