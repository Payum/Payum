# Save a card and charge it later

A customer enters their card once, and you charge it again later without them. Payum stores payment methods
the same way for every gateway. Read
[Save a payment method and charge it later](../stored-payment-methods.md) first: it sets up the storages and
the customer. This page shows the steps with the [Stripe.js](js.md) gateway, registered as `stripe_js`.

## Save the card while the customer pays

Link a new `StoredPaymentMethod` to the payment:

```php
<?php
// prepare.php

use Payum\Core\Model\Customer;
use Payum\Core\Model\Payment;
use Payum\Core\Model\StoredPaymentMethod;

require __DIR__.'/config.php';

$customer = $payum->getStorage(Customer::class)->find('customer-42');

$method = new StoredPaymentMethod();
$method->setGatewayName('stripe_js');
$method->setCustomer($customer);
$payum->getStorage(StoredPaymentMethod::class)->update($method);

$payment = new Payment();
$payment->setNumber(uniqid());
$payment->setTotalAmount(1234);
$payment->setCurrencyCode('EUR');
$payment->setDescription('First month');
$payment->setCustomer($customer);
$payment->setStoredPaymentMethod($method);

header('Location: '.$payum->prepare('stripe_js', $payment, 'done.php')->getTargetUrl());
```

The Payment Element then offers only payment methods Stripe can charge again, and tells the customer you
will. Once they paid, `$method` holds Stripe's reference and what to show the customer, such as `visa` and
`4242`. Payum creates the customer at Stripe and records its id on your `Customer`.

## Save a card without a payment

Send the customer to a `SavePaymentMethod` token, as
[Save a method without taking a payment](../stored-payment-methods.md#save-a-method-without-taking-a-payment)
shows, with `'stripe_js'` as the gateway name. They see the same page, with a **Save** button. Add
`setup_intent.succeeded` to your Stripe webhook, so that you hear about bank debits, which can take days to
confirm.

## Charge the card later

Link the saved method to a new payment and capture it, for example from a cron job:

```php
<?php

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Model\Payment;

$payment = new Payment();
$payment->setNumber(uniqid());
$payment->setTotalAmount(1234);
$payment->setCurrencyCode('EUR');
$payment->setCustomer($method->getCustomer());
$payment->setStoredPaymentMethod($method);
$payum->getStorage(Payment::class)->update($payment);

$result = $payum->getGateway('stripe_js')->execute(CaptureCommand::forPayment($payment));

$payum->getStorage(Payment::class)->update($payment);

if ($result->isFailed()) {
    echo $result->failure->reason->name;
}
```

When the reason is `AuthenticationRequired`, the bank wants the customer to confirm. Send them a link to a
capture token for the payment, where they can.

## Delete the card

A `DeletePaymentMethodCommand` removes the card from the customer at Stripe. See
[Delete a saved method](../stored-payment-methods.md#delete-a-saved-method). Stripe cannot attach a removed
card again: the customer has to enter it once more.

## The 1.x gateway

This section is for applications that still use the deprecated `stripe_js` factory.

### Store card

This is a usual charge as we showed it in [Stripe.js](js.md#the-1.x-gateway) with only these additions:

```php
<?php
// prepare.php

/** @var \Payum\Core\Model\PaymentInterface $payment */

$payment->setDetails(new \ArrayObject([
    // everything in this section is never sent to the payment gateway
    'local' => [
        'save_card' => true,
    ],
]));
```

once the first payment is done you can get the customer id and store it somewhere

```php
<?php
// done.php

use Payum\Core\Request\GetCreditCardToken;

/** @var \Payum\Core\Model\PaymentInterface $payment */
/** @var \Payum\Core\GatewayInterface $gateway */

$gateway->execute($getToken = new GetCreditCardToken($payment));

$token = $getToken->token; // if not null you are done. store it somewhere
```

### Use stored card

This is a usual charge as we showed it in [Stripe.js](js.md#the-1.x-gateway) with only these additions:

```php
<?php
// prepare.php

use Payum\Core\Model\CreditCard;

/** @var \Payum\Core\Model\Payment $payment */

$card = new CreditCard();
$card->setToken($token);
$payment->setCreditCard($card);

// capture the payment
```

### Links

* [https://support.stripe.com/questions/can-i-save-a-card-and-charge-it-later](https://support.stripe.com/questions/can-i-save-a-card-and-charge-it-later)
* [https://stripe.com/docs/charges](https://stripe.com/docs/charges)

***

### Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
