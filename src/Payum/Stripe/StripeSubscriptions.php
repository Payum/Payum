<?php

declare(strict_types=1);

namespace Payum\Stripe;

use DateTimeImmutable;
use Money\Currency;
use Money\Money;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\WebhookEvent;
use Payum\Core\Model\StoredPaymentMethodInterface;
use Payum\Core\Model\SubscriptionInterface;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NotifyResult;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Renewal;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Result\SubscriptionDetails;
use Payum\Core\Result\SubscriptionStatus;
use Stripe\ErrorObject;
use Stripe\Exception\ApiErrorException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\SetupIntent;
use Stripe\StripeObject;
use Stripe\Subscription;
use function is_string;
use function max;
use function str_starts_with;
use function strtoupper;

/**
 * Turns a Stripe subscription and its invoices into what Payum records about them.
 */
final class StripeSubscriptions
{
    public const SUBSCRIPTION = 'subscription';

    private const EXPAND = ['default_payment_method', 'pending_setup_intent'];

    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    /**
     * The subscription's id at Stripe. The details know it before the subscription has a reference, and name
     * the newest one when the first was never paid for.
     */
    public static function id(SubscriptionInterface $subscription): ?string
    {
        $id = ArrayObject::ensureArrayObject($subscription->getDetails())[self::SUBSCRIPTION] ?? null;

        return is_string($id) ? $id : $subscription->getReference();
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws ApiErrorException
     */
    public function create(array $params, ?string $idempotencyKey = null): Subscription
    {
        return $this->api->client()->subscriptions->create($params + [
            'expand' => self::EXPAND,
        ], StripeApi::options($idempotencyKey));
    }

    /**
     * @throws ApiErrorException
     */
    public function retrieve(string $id): Subscription
    {
        return $this->api->client()->subscriptions->retrieve($id, [
            'expand' => self::EXPAND,
        ]);
    }

    /**
     * @throws ApiErrorException
     */
    public function cancel(string $id, bool $atPeriodEnd, ?string $idempotencyKey = null): Subscription
    {
        $subscriptions = $this->api->client()->subscriptions;

        if ($atPeriodEnd) {
            return $subscriptions->update($id, [
                'cancel_at_period_end' => true,
                'expand' => self::EXPAND,
            ], StripeApi::options($idempotencyKey));
        }

        try {
            return $subscriptions->cancel($id, [
                'expand' => self::EXPAND,
            ], StripeApi::options($idempotencyKey));
        } catch (ApiErrorException $e) {
            if (ErrorObject::CODE_RESOURCE_MISSING !== $e->getStripeCode()) {
                throw $e;
            }

            // Stripe also answers this for a subscription that is canceled already, which can still be read.
            return $this->retrieve($id);
        }
    }

    /**
     * @throws ApiErrorException
     */
    public function invoice(string $id): Invoice
    {
        return $this->api->client()->invoices->retrieve($id, [
            'expand' => ['confirmation_secret', 'payments.data.payment.payment_intent'],
        ]);
    }

    /**
     * Charges the trial's end to the method the customer gave during it. Stripe attaches that method to the
     * customer, but uses it for the subscription only when told to.
     *
     * @throws ApiErrorException
     */
    public function adoptSetup(Context $context, Subscription $subscription): Subscription
    {
        $known = StripeState::setup(ArrayObject::ensureArrayObject($context->subscription()?->getDetails() ?? []));

        if (null === $known || null !== ($subscription->default_payment_method ?? null) || Subscription::STATUS_TRIALING !== $subscription->status) {
            return $subscription;
        }

        $setup = $this->api->retrieveSetup($known['id']);
        $method = SetupIntent::STATUS_SUCCEEDED === $setup->status ? StripePaymentMethod::fromSetup($setup)?->reference : null;

        return null === $method ? $subscription : $this->api->client()->subscriptions->update($subscription->id, [
            'default_payment_method' => $method,
            'expand' => self::EXPAND,
        ]);
    }

    /**
     * Stripe does not deliver events in order, so the subscription and the invoice are read again instead of
     * taken from the event.
     *
     * @throws ApiErrorException
     */
    public function notify(WebhookEvent $event, Context $context): NotifyResult
    {
        $subscription = $context->subscription();

        if (! $subscription instanceof SubscriptionInterface) {
            // Stripe reports every subscription on the account here, including those Payum did not make.
            return null === $event->merchantReference ? NotifyResult::ignored() : NotifyResult::retry();
        }

        $known = self::id($subscription);

        if (null === $event->reference || (null === $known ? $event->merchantReference !== $context->merchantReference() : $known !== $event->reference)) {
            return NotifyResult::ignored();
        }

        $renewal = str_starts_with((string) $event->type, 'invoice.')
            ? self::renewal($this->invoice($event->payload['data']['object']['id']))
            : null;
        $result = $this->report($context, $event->reference);

        return $renewal instanceof Renewal ? $result->withRenewal($renewal) : $result;
    }

    /**
     * @throws ApiErrorException
     */
    public function report(Context $context, string $id): NotifyResult
    {
        $subscription = $this->adoptSetup($context, $this->retrieve($id));
        $result = NotifyResult::handled()->withSubscription(self::details($subscription));
        $method = self::storedPaymentMethod($context, $subscription);

        return $method instanceof StoredPaymentMethodDetails ? $result->withStoredPaymentMethod($method) : $result;
    }

    public static function details(Subscription $subscription): SubscriptionDetails
    {
        $periodEnd = null;

        foreach ($subscription->items->data ?? [] as $item) {
            $periodEnd = max($periodEnd, $item->current_period_end ?? null);
        }

        $cancelAt = $subscription->cancel_at ?? (true === ($subscription->cancel_at_period_end ?? false) ? $periodEnd : null);

        return new SubscriptionDetails(
            status: self::status($subscription),
            reference: $subscription->id,
            currentPeriodEnd: self::date($periodEnd),
            cancelAt: self::date($cancelAt),
            // Until it ends, canceled_at is when the cancellation at the period end was asked for.
            canceledAt: Subscription::STATUS_CANCELED === $subscription->status ? self::date($subscription->canceled_at ?? $subscription->ended_at ?? null) : null,
        );
    }

    /**
     * Whether a subscription that starts with a trial still waits for a payment method.
     */
    public static function awaitsSetup(Subscription $subscription): bool
    {
        $setup = $subscription->pending_setup_intent ?? null;

        return $setup instanceof SetupIntent && SetupIntent::STATUS_PROCESSING !== $setup->status && null === ($subscription->default_payment_method ?? null);
    }

    /**
     * The charge behind an invoice, or null when it took no money, as the one that starts a trial.
     */
    public static function renewal(Invoice $invoice): ?Renewal
    {
        $intent = self::intent($invoice);
        $status = match (true) {
            Invoice::STATUS_PAID === $invoice->status => PaymentStatus::Captured,
            PaymentIntent::STATUS_PROCESSING === $intent?->status => PaymentStatus::Pending,
            default => PaymentStatus::Failed,
        };
        $amount = PaymentStatus::Captured === $status ? $invoice->amount_paid : $invoice->amount_due;

        if (0 === $amount) {
            return null;
        }

        $periodEnd = null;

        foreach ($invoice->lines->data ?? [] as $line) {
            $periodEnd = max($periodEnd, $line->period->end ?? null);
        }

        return new Renewal(
            $invoice->id,
            new Money($amount, new Currency(strtoupper($invoice->currency))),
            $status,
            isFirst: Invoice::BILLING_REASON_SUBSCRIPTION_CREATE === ($invoice->billing_reason ?? null),
            failure: PaymentStatus::Failed === $status ? self::failure($intent) : null,
            periodEnd: self::date($periodEnd),
            details: self::paymentDetails($invoice, $intent, $amount),
            references: $intent instanceof PaymentIntent ? [$intent->id] : [],
        );
    }

    /**
     * The PaymentIntent that paid the invoice, or the one that is meant to while it is unpaid.
     */
    public static function intent(Invoice $invoice): ?PaymentIntent
    {
        $found = null;
        $isPaid = Invoice::STATUS_PAID === $invoice->status;

        foreach ($invoice->payments->data ?? [] as $payment) {
            $intent = $payment->payment->payment_intent ?? null;

            // An invoice paid outside Stripe still lists the PaymentIntent that nobody paid.
            if ($isPaid && PaymentIntent::STATUS_SUCCEEDED !== ($intent->status ?? null)) {
                continue;
            }

            if ($intent instanceof PaymentIntent && (null === $found || true === ($payment->is_default ?? false))) {
                $found = $intent;
            }
        }

        return $found;
    }

    /**
     * What Stripe saved, for a subscription linked to a method that has no reference yet.
     */
    public static function storedPaymentMethod(Context $context, Subscription $subscription): ?StoredPaymentMethodDetails
    {
        $stored = $context->subscription()?->getStoredPaymentMethod();
        $method = $subscription->default_payment_method ?? null;

        if (! $stored instanceof StoredPaymentMethodInterface || null !== $stored->getReference() || ! $method instanceof PaymentMethod) {
            return null;
        }

        return StripePaymentMethod::details($method, is_string($subscription->customer) ? $subscription->customer : null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function paymentDetails(Invoice $invoice, ?PaymentIntent $intent, int $amount): array
    {
        $details = new ArrayObject([
            StripeState::INVOICE => $invoice->id,
            StripeState::INTENT => null,
        ]);

        if ($intent instanceof PaymentIntent) {
            StripeState::writeIntent($details, $intent, $amount, strtoupper($invoice->currency));
        }

        return $details->toUnsafeArray();
    }

    private static function failure(?PaymentIntent $intent): Failure
    {
        $error = $intent->last_payment_error ?? null;

        return match (true) {
            $error instanceof StripeObject => StripeFailure::create($error->code ?? null, $error->decline_code ?? null, $error->message ?? null),
            PaymentIntent::STATUS_REQUIRES_ACTION === ($intent->status ?? null) => StripeFailure::create('authentication_required', null, null),
            default => new Failure(FailureReason::Declined),
        };
    }

    private static function status(Subscription $subscription): SubscriptionStatus
    {
        return match ($subscription->status) {
            Subscription::STATUS_INCOMPLETE => SubscriptionStatus::Pending,
            Subscription::STATUS_TRIALING => self::awaitsSetup($subscription) ? SubscriptionStatus::Pending : SubscriptionStatus::Trialing,
            Subscription::STATUS_ACTIVE => SubscriptionStatus::Active,
            Subscription::STATUS_PAST_DUE, Subscription::STATUS_UNPAID => SubscriptionStatus::PastDue,
            Subscription::STATUS_PAUSED => SubscriptionStatus::Paused,
            Subscription::STATUS_CANCELED, Subscription::STATUS_INCOMPLETE_EXPIRED => SubscriptionStatus::Canceled,
            default => SubscriptionStatus::Unknown,
        };
    }

    private static function date(?int $timestamp): ?DateTimeImmutable
    {
        return null === $timestamp ? null : new DateTimeImmutable('@' . $timestamp);
    }
}
