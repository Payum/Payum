# Subscription billing

Stripe can charge a customer on a schedule and retry a card that fails. Payum runs subscriptions the same way
for every gateway. Read [Charge a customer on a schedule](../subscriptions.md) first: it sets up the
storages and shows the scripts. This page shows what is specific to Stripe, with the [Stripe.js](js.md)
gateway registered as `stripe_js`.

## Create a subscription

```php
<?php
// prepare-subscription.php

use Payum\Core\Model\BillingInterval;
use Payum\Core\Model\Customer;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Model\Subscription;
use Payum\Core\Model\SubscriptionSchedule;
use Payum\Core\Security\TokenPurpose;

require __DIR__.'/config.php';

$customer = $payum->getStorage(Customer::class)->find('customer-42');

$method = new StoredPaymentMethod();
$method->setGatewayName('stripe_js');
$method->setCustomer($customer);
$payum->getStorage(StoredPaymentMethod::class)->update($method);

$subscription = new Subscription();
$subscription->setGatewayName('stripe_js');
$subscription->setSchedule(SubscriptionSchedule::Gateway);
$subscription->setCustomer($customer);
$subscription->setStoredPaymentMethod($method);
$subscription->setTotalAmount(1000);
$subscription->setCurrencyCode('EUR');
$subscription->setInterval(BillingInterval::fromString('1 month'));
$subscription->setDescription('Pro plan');
$payum->getStorage(Subscription::class)->update($subscription);

$token = $payum->getTokenIssuer()->create(TokenPurpose::CreateSubscription, 'stripe_js', $subscription, 'subscribed.php');

header('Location: '.$token->getTargetUrl());
```

`subscribe.php` shows the Payment Element, and the customer pays the first period there. Stripe charges the
same payment method for each period after that.

{% hint style="info" %}
Always link a `StoredPaymentMethod`, as above. Payum records the customer's id at Stripe together with the
method. Without it, the customer's next subscription creates a second customer at Stripe.
{% endhint %}

Some choices you have:

* **Use a price from the Stripe Dashboard.** Call `$subscription->setPlanReference('price_...')`, and leave
  out the amount and the interval. Without it, Payum creates a price and a product for each subscription,
  named after its description. Prefer a price of your own when many customers take the same plan.
* **Start with a free trial.** Call `$subscription->setStartAt(new DateTimeImmutable('+14 days'))`. The
  customer saves a payment method on the page and pays nothing until then. When they leave without saving
  one, Stripe cancels the subscription at the end of the trial.
* **Charge a method the customer saved before.** Link that `StoredPaymentMethod`. You can then also create
  the subscription without the customer:

```php
<?php

use Payum\Core\Command\CreateSubscriptionCommand;
use Payum\Core\Model\Subscription;

$result = $payum->getGateway('stripe_js')->execute(CreateSubscriptionCommand::forSubscription($subscription));

$payum->getStorage(Subscription::class)->update($subscription);
```

Payum cannot make a Stripe subscription end after a number of charges. A subscription with `setCycles()` is
refused with `FailureReason::Configuration`. Cancel it yourself when it has run long enough.

A customer has 23 hours to pay the first period. After that Stripe gives up on the subscription, and the
customer starts a new one when they open the link again.

## Receive the renewals

Stripe reports every charge by webhook. Set the webhook up as [Stripe.js](js.md#receive-webhooks) shows, and
add these events:

* `invoice.paid` and `invoice.payment_failed`
* `customer.subscription.updated` and `customer.subscription.deleted`
* `setup_intent.succeeded`, for trials

Payum records each charge as a payment linked to the subscription.
[Know about each charge](../subscriptions.md#know-about-each-charge) shows how to react to them. The
payment's number is the id of Stripe's invoice, unless you create the payments with a factory of your own.

## Refund a charge

Refund the first charge or any renewal like every other payment, in full or in part:

```php
<?php

use Payum\Core\Command\RefundCommand;
use Payum\Core\Model\Payment;

require __DIR__.'/config.php';

$payment = $payum->getStorage(Payment::class)->find('in_...');

$payum->getGateway('stripe_js')->execute(RefundCommand::forPayment($payment, 250)); // leave out 250 to refund all of it

$payum->getStorage(Payment::class)->update($payment);
```

`find()` takes the id your storage gives the payment. The sample works with a storage that uses the
payment's number as its id.

A refund does not cancel the subscription: Stripe charges the customer again at the next period. To stop
that, [cancel the subscription](#cancel-or-refresh-a-subscription) too.

Payum also records refunds you make in the Stripe Dashboard, and disputes, when your webhook receives
`charge.refunded`, `charge.dispute.created` and `charge.dispute.closed`.

{% hint style="warning" %}
An invoice you marked as paid outside Stripe has no charge to give back. Refunding its payment throws a
`Payum\Core\Exception\LogicException`. Return the money the way the customer paid it.
{% endhint %}

## Cancel or refresh a subscription

[Cancel the subscription](../subscriptions.md#cancel-the-subscription) and
[Read the state from the PSP](../subscriptions.md#read-the-state-from-the-psp) work as described there. The
gateway can also cancel at the end of the period the customer paid for.

## The 1.x gateway

This section is for applications that still use a deprecated Stripe factory.

### Create a plan

```php
<?php
// prepare.php

use Payum\Stripe\Request\Api\CreatePlan;

$plan = new \ArrayObject([
    "amount" => 2000,
    "interval" => "month",
    "currency" => "usd",
    "id" => "gold",
    "product" => [
        "name" => "Amazing Gold Plan"
    ]
]);

/** @var \Payum\Core\Payum $payum */
$payum->getGateway('gatewayName')->execute(new CreatePlan($plan));
```

or with existing product, for example [Stripe API: Create a Plan](https://stripe.com/docs/api/plans/create)

```php
<?php
// prepare.php

use Payum\Stripe\Request\Api\CreatePlan;

$plan = new \ArrayObject([
    "amount" => 2000,
    "interval" => "month",
    "currency" => "usd",
    "id" => "gold",
    "product" => "prod_NjpI7DbZx6AlWQ" // Product ID
]);

/** @var \Payum\Core\Payum $payum */
$payum->getGateway('gatewayName')->execute(new CreatePlan($plan));
```

### Subscribing a customer to a plan

This is a usual charge as we showed it in [get-it-started](../get-it-started.md) with only these additions:

```php
<?php
// prepare.php

/** @var \Payum\Core\Model\PaymentInterface $payment */

$payment->setDetails(new \ArrayObject([
    'amount' => 2000,
    'currency' => 'USD',

    // everything in this section is never sent to the payment gateway
    'local' => [
        'save_card' => true,
        'customer' => ['plan' => $plan['id']],
    ],
]));
```

***

### Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
