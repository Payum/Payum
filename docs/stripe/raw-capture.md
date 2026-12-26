# Raw capture

Raw capture means your server handles the card number itself and sends it to Stripe. Almost nobody needs
this.

{% hint style="danger" %}
**Use [Stripe Checkout](checkout.md), [Stripe.js](js.md) or [Stripe Direct](direct.md) with a reference
instead.** With those, the card number never touches your server. Stripe strongly recommends that everyone
does.

To send raw card numbers you need both of these:

- **PCI DSS compliance for a business that handles card data.** Stripe asks for a completed SAQ D, or an
  on-site assessment for the largest merchants. It can mean more than 300 security controls.
- **Stripe's permission.** Raw card data is off until Stripe's support team enables it on your account. They
  ask for your PCI documents and a description of the systems that handle the cards. See
  [Enabling access to raw card data APIs](https://support.stripe.com/questions/enabling-access-to-raw-card-data-apis).
{% endhint %}

## Charge a card

Set up `config.php` as [Stripe Direct](direct.md#configure) shows. Put the card on the payment and run the
command in the same request:

```php
<?php
// pay.php

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Model\CreditCard;
use Payum\Core\Model\Payment;

require __DIR__.'/config.php';

$card = new CreditCard();
$card->setHolder('Jane Doe');
$card->setNumber('4242424242424242');
$card->setExpireAt(new DateTime('2030-12-31'));
$card->setSecurityCode('123');

$payment = $payum->getStorage(Payment::class)->create();
$payment->setNumber(uniqid());
$payment->setCurrencyCode('EUR');
$payment->setTotalAmount(1234);
$payment->setCreditCard($card);

$token = $payum->prepare('stripe', $payment, 'done.php');

$result = $payum->getGateway('stripe')->execute(new CaptureCommand($token, $payment));

respond($payum, $result, $token);
```

When the card needs 3-D Secure, `respond()` sends the customer to their bank. They come back to
`capture.php`, the script from [Stripe Direct](direct.md#take-a-payment).

- **Pass the payment as well as the token.** The number and the CVC are never saved, so a payment loaded
  from its token no longer has them.
- **Do not write the card anywhere yourself.** Payum keeps it out of the payment's details and its own
  messages. Your web server, your error tracker and your own logs are up to you. Set
  `zend.exception_ignore_args = On` in production, so that no stack trace carries it.
- **A card with only a token is not charged.** Payum 1.x read it as a Stripe customer id. Use a
  [stored payment method](../stored-payment-methods.md) instead.

## Let Payum show the card form

Payum can also ask the customer for the card. Turn its card form on in `config.php`:

```php
    ->registerGateway('stripe', new StripeDirectConfig(
        publishableKey: 'pk_test_…',
        secretKey: 'sk_test_…',
        cardForm: true,
    ))
```

When neither the command nor the payment brings a card, `respond()` now shows the form on `capture.php` and the
gateway charges what the customer types in. All you need is the token:

```php
<?php
// capture.php

use GuzzleHttp\Psr7\ServerRequest;
use Payum\Core\Command\CaptureCommand;

require __DIR__.'/config.php';

$token = $payum->getHttpRequestVerifier()->verify(ServerRequest::fromGlobals());
$result = $payum->getGateway($token->getGatewayName())->execute(CaptureCommand::forToken($token));

respond($payum, $result, $token);
```

Everything at the top of this page applies: the card number reaches your server. To change how the form
looks, see [Use Payum's card form](../working-with-sensitive-information.md#use-payums-card-form).

## Payum 1.x

With the deprecated `stripe_direct` factory, put what to charge in the details. The fields are those of a
Stripe charge, and the amount is in the currency's smallest unit:

```php
<?php
// prepare.php

use Payum\Core\Model\ArrayObject;

require __DIR__.'/config.php';

$storage = $payum->getStorage(ArrayObject::class);

$details = $storage->create();
$details['amount'] = 1000; // 10.00 USD
$details['currency'] = 'USD';
$details['description'] = 'A description';
$details['card'] = 'tok_visa';

$storage->update($details);

$captureToken = $payum->getTokenFactory()->createCaptureToken('stripe', $details, 'done.php');

header('Location: '.$captureToken->getTargetUrl());
```

***

### Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
