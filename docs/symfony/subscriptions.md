# Charge a customer on a schedule

A subscription charges the same customer again and again, such as a monthly fee. Either the provider keeps
the schedule and charges the customer itself, or your application keeps it and charges a payment method the
customer saved. This page sets both up in a Symfony application.
[Charge a customer on a schedule](../subscriptions.md) explains the two modes, the statuses and what Payum
leaves to you.

## Set up

Create the subscription entity and link your payment to it, as
[Store subscriptions](storages.md#store-subscriptions) shows, next to the customer and stored method
entities. Register a storage for each, and a storage of reference records, so Payum recognises a renewal
webhook the provider sends twice:

```yaml
# config/packages/payum.yaml
payum:
    storages:
        App\Entity\Payment: { doctrine: orm }
        App\Entity\Customer: { doctrine: orm }
        App\Entity\StoredPaymentMethod: { doctrine: orm }
        App\Entity\Subscription: { doctrine: orm }
        App\Entity\ReferenceRecord: { doctrine: orm }

    subscriptions:
        renewal_payment_class: App\Entity\Payment
```

For each renewal the provider reports, Payum creates a payment of `renewal_payment_class`, links it to the
subscription and saves it. Without the key it creates `Payum\Core\Model\Payment`, which then needs a storage
of its own.

To create an order for each renewal, or fill in fields of your own, write a service implementing
`Payum\Core\Subscription\RenewalPaymentFactoryInterface` and name it instead:

```yaml
# config/packages/payum.yaml
payum:
    subscriptions:
        renewal_payment_factory: App\Payment\RenewalPaymentFactory
```

Its `create()` gets the subscription and the `Payum\Core\Result\Renewal` the provider reported, and returns
an unsaved payment. Set one of the two keys, not both.

## Let the provider schedule the charges

Ask the gateway first: it needs `Capability::CreateSubscription`.

### Create the subscription

Save a subscription and send the customer to a `CreateSubscription` token. The bundle's
`/payment/subscribe/{payum_token}` route runs the gateway, which may send the customer to the provider to
approve it, and then redirects to your route:

```php
<?php
// src/Controller/SubscriptionController.php

namespace App\Controller;

use App\Entity\Subscription;
use Payum\Core\Model\BillingInterval;
use Payum\Core\Model\SubscriptionSchedule;
use Payum\Core\Payum;
use Payum\Core\Result\SubscriptionStatus;
use Payum\Core\Security\TokenIssuerInterface;
use Payum\Core\Security\TokenPurpose;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SubscriptionController extends AbstractController
{
    #[Route('/subscribe/pro', name: 'app_subscribe_pro')]
    public function subscribe(Payum $payum, TokenIssuerInterface $tokens): RedirectResponse
    {
        $subscription = new Subscription();
        $subscription->setGatewayName('acme');
        $subscription->setSchedule(SubscriptionSchedule::Gateway);
        $subscription->setCustomer($this->getUser());
        $subscription->setTotalAmount(1000);
        $subscription->setCurrencyCode('EUR');
        $subscription->setInterval(BillingInterval::fromString('1 month'));
        $subscription->setDescription('Pro plan');
        $payum->getStorage(Subscription::class)->update($subscription);

        $token = $tokens->create(TokenPurpose::CreateSubscription, 'acme', $subscription, 'app_subscribed');

        return $this->redirect($token->getTargetUrl());
    }

    #[Route('/subscribed', name: 'app_subscribed')]
    public function subscribed(Request $request, Payum $payum): Response
    {
        $token = $payum->getHttpRequestVerifier()->verify($request);
        $payum->getHttpRequestVerifier()->invalidate($token);

        $identity = $token->getDetails();
        $subscription = $payum->getStorage($identity->getClass())->find($identity);

        if (SubscriptionStatus::Active === $subscription->getStatus()) {
            return new Response('You are subscribed.');
        }

        return new Response('Your subscription is '.$subscription->getStatus()->value.'.');
    }
}
```

Payum writes what the provider reports onto the subscription and saves it: the provider's id for it, its
status and the end of the current period. Some providers charge only for a plan set up in their dashboard:
pass its id with `setPlanReference()`. `setStartAt()` delays the first charge, for a free trial, and
`setCycles()` stops after a number of charges.

### Receive the renewals

The provider charges the customer each period and tells you with a webhook. Set up the bundle's notify
routes as [Receive webhooks](webhooks.md) shows. For each charge, Payum creates and saves a renewal payment
and dispatches the events in [Know about each charge](#know-about-each-charge).

### Cancel or refresh the subscription

```php
use Payum\Core\Command\CancelSubscriptionCommand;
use Payum\Core\Command\SyncSubscriptionCommand;

$gateway = $payum->getGateway($subscription->getGatewayName());

// now, or at the end of the period the customer paid for
$gateway->execute(CancelSubscriptionCommand::forSubscription($subscription, atPeriodEnd: true));

// ask the provider for the current state, for example from an admin page
$gateway->execute(SyncSubscriptionCommand::forSubscription($subscription));
```

Payum records the result on the subscription and saves it. Cancelling at the period end needs
`Capability::CancelAtPeriodEnd`.

## Let your application schedule the charges

Use this mode when the provider has no subscriptions but can charge a saved method
(`Capability::StoredPaymentMethods` and `Capability::Recurring`).

### Take the first payment

Create a subscription with `SubscriptionSchedule::Application` and a new stored method, and take the first
payment with both linked to it. The customer approves it, and the gateway saves the method during the
payment:

```php
use App\Entity\Payment;
use App\Entity\StoredPaymentMethod;
use App\Entity\Subscription;
use Payum\Core\Model\BillingInterval;
use Payum\Core\Model\SubscriptionSchedule;

#[Route('/subscribe/basic', name: 'app_subscribe_basic')]
public function subscribeBasic(Payum $payum): RedirectResponse
{
    $customer = $this->getUser();

    $method = new StoredPaymentMethod();
    $method->setGatewayName('acme');
    $method->setCustomer($customer);
    $payum->getStorage(StoredPaymentMethod::class)->update($method);

    $subscription = new Subscription();
    $subscription->setGatewayName('acme');
    $subscription->setSchedule(SubscriptionSchedule::Application);
    $subscription->setCustomer($customer);
    $subscription->setStoredPaymentMethod($method);
    $subscription->setTotalAmount(1000);
    $subscription->setCurrencyCode('EUR');
    $subscription->setInterval(BillingInterval::fromString('1 month'));
    $payum->getStorage(Subscription::class)->update($subscription);

    $payment = new Payment();
    $payment->setNumber(uniqid());
    $payment->setCurrencyCode('EUR');
    $payment->setTotalAmount(1000);
    $payment->setCustomer($customer);
    $payment->setStoredPaymentMethod($method);
    $payment->setSubscription($subscription);

    return $this->redirect($payum->prepare('acme', $payment, 'app_payment_done')->getTargetUrl());
}
```

### Charge each renewal

Charge the subscriptions that are due from a console command, run by cron or the Symfony Scheduler:

```php
<?php
// src/Command/RenewSubscriptionsCommand.php

namespace App\Command;

use App\Entity\Payment;
use App\Repository\SubscriptionRepository;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Payum;
use Payum\Core\Result\StoredPaymentMethodStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:subscriptions:renew')]
final class RenewSubscriptionsCommand extends Command
{
    public function __construct(
        private readonly Payum $payum,
        private readonly SubscriptionRepository $subscriptions,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach ($this->subscriptions->findDue(new \DateTimeImmutable()) as $subscription) {
            $method = $subscription->getStoredPaymentMethod();
            if (StoredPaymentMethodStatus::Active !== $method?->getStatus()) {
                continue; // ask the customer for a new payment method
            }

            $payment = new Payment();
            $payment->setNumber(uniqid());
            $payment->setCurrencyCode($subscription->getCurrencyCode());
            $payment->setTotalAmount($subscription->getTotalAmount());
            $payment->setCustomer($subscription->getCustomer());
            $payment->setStoredPaymentMethod($method);
            $payment->setSubscription($subscription);
            $this->payum->getStorage(Payment::class)->update($payment);

            $this->payum->getGateway($subscription->getGatewayName())->execute(CaptureCommand::forPayment($payment));
        }

        return Command::SUCCESS;
    }
}
```

`findDue()` is your own repository method, for example subscriptions whose current period ends before now.
In this mode Payum never changes the subscription's status or period: set them from the listener below.
When the bank wants the customer to confirm a charge, the result fails with
`FailureReason::AuthenticationRequired`. [When the bank wants the customer back](../subscriptions.md#when-the-bank-wants-the-customer-back)
shows what to send them.

## Know about each charge

Payum dispatches `SubscriptionPaymentSucceeded` and `SubscriptionPaymentFailed` for each charge, in both
modes, and `SubscriptionStatusChanged` for each status it records on a subscription. Listen to them like
any Symfony event. This listener extends an application-scheduled subscription by one period after each
charge:

```php
<?php
// src/EventListener/SubscriptionListener.php

namespace App\EventListener;

use App\Entity\Subscription;
use Payum\Core\Event\SubscriptionPaymentFailed;
use Payum\Core\Event\SubscriptionPaymentSucceeded;
use Payum\Core\Event\SubscriptionStatusChanged;
use Payum\Core\Model\SubscriptionSchedule;
use Payum\Core\Payum;
use Payum\Core\Result\SubscriptionStatus;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class SubscriptionListener
{
    public function __construct(private readonly Payum $payum)
    {
    }

    #[AsEventListener]
    public function onSucceeded(SubscriptionPaymentSucceeded $event): void
    {
        $subscription = $event->subscription;
        if (! $subscription instanceof Subscription || SubscriptionSchedule::Application !== $subscription->getSchedule()) {
            return;
        }

        $periodStart = $subscription->getCurrentPeriodEnd() ?? new \DateTimeImmutable();
        $subscription->setStatus(SubscriptionStatus::Active);
        $subscription->setCurrentPeriodEnd($periodStart->modify('+'.$subscription->getInterval()->toString()));
        $this->payum->getStorage(Subscription::class)->update($subscription);
    }

    #[AsEventListener]
    public function onFailed(SubscriptionPaymentFailed $event): void
    {
        $subscription = $event->subscription;
        if ($subscription instanceof Subscription && SubscriptionSchedule::Application === $subscription->getSchedule()) {
            $subscription->setStatus(SubscriptionStatus::PastDue);
            $this->payum->getStorage(Subscription::class)->update($subscription);
        }
    }

    #[AsEventListener]
    public function onStatusChanged(SubscriptionStatusChanged $event): void
    {
        if (SubscriptionStatus::Canceled === $event->to || SubscriptionStatus::Expired === $event->to) {
            // take away the customer's access
        }
    }
}
```

`$event->isFirst` is true for the charge that started the subscription, for a welcome email.
[Know about each charge](../subscriptions.md#know-about-each-charge) covers the details of each event.

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
