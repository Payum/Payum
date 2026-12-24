<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use DateTimeImmutable;
use Payum\Core\Command\CreateSubscriptionCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\CreateSubscriptionHandlerInterface;
use Payum\Core\Model\SubscriptionInterface;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Renewal;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Result\SubscriptionResult;
use Payum\Core\Security\TokenInterface;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeJsPage;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Payum\Stripe\StripeSubscriptions;
use Psr\Clock\ClockInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use Stripe\Subscription;
use function array_filter;
use function is_string;

final class JsCreateSubscriptionHandler implements CreateSubscriptionHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripeJsPage $page,
        private readonly StripePayments $payments,
        private readonly StripeSubscriptions $subscriptions,
        private readonly ClockInterface $clock,
    ) {
    }

    public function handle(CreateSubscriptionCommand $command, Context $context): SubscriptionResult
    {
        $model = $context->subscription() ?? throw new LogicException('There is no subscription to create.');
        $hasMethod = null !== $model->getStoredPaymentMethod()?->getReference();
        $returnUrl = $context->token() instanceof TokenInterface || ! $hasMethod ? $this->page->returnUrl($context) : null;

        if (null === $model->getPlanReference() && (null === $model->getMoney() || null === $model->getInterval())) {
            return self::misconfigured('Give the subscription a plan reference, or an amount and an interval.');
        }

        if (null !== $model->getCycles()) {
            return self::misconfigured('Payum cannot make a Stripe subscription end after a number of charges. Leave the cycles out and cancel the subscription yourself.');
        }

        try {
            $id = StripeSubscriptions::id($model);
            $subscription = null === $id ? null : $this->subscriptions->adoptSetup($context, $this->subscriptions->retrieve($id));

            // Stripe gives up on a subscription whose first invoice is not paid within 23 hours.
            if (null === $subscription || Subscription::STATUS_INCOMPLETE_EXPIRED === $subscription->status) {
                $subscription = $this->create($context, $model, $subscription);
            }

            return Subscription::STATUS_INCOMPLETE === $subscription->status || null !== $returnUrl && StripeSubscriptions::awaitsSetup($subscription)
                ? $this->unfinished($subscription, $returnUrl)
                : $this->finished($context, $subscription);
        } catch (ApiErrorException $e) {
            return SubscriptionResult::failed(StripeFailure::fromException($e));
        }
    }

    /**
     * @throws ApiErrorException
     */
    private function create(Context $context, SubscriptionInterface $model, ?Subscription $expired): Subscription
    {
        $customer = $expired->customer ?? $this->payments->customer($context);

        if (! is_string($customer)) {
            throw new LogicException('Stripe bills a subscription to a customer. Give the subscription a customer first.');
        }

        // The key of the first try would make Stripe answer with the subscription that expired.
        $idempotencyKey = $expired instanceof Subscription ? null : $context->idempotencyKey();
        $method = $model->getStoredPaymentMethod()?->getReference();
        $hasCustomer = $context->token() instanceof TokenInterface;
        $startAt = $model->getStartAt();
        $hasTrial = $startAt instanceof DateTimeImmutable && $startAt > $this->clock->now();

        $subscription = $this->subscriptions->create(array_filter([
            'customer' => $customer,
            'items' => [[
                'price' => $this->price($model, $idempotencyKey),
            ]],
            'default_payment_method' => $method,
            'payment_behavior' => match (true) {
                null === $method => 'default_incomplete',
                $hasCustomer => 'allow_incomplete',
                default => 'error_if_incomplete',
            },
            'payment_settings' => [
                'save_default_payment_method' => 'on_subscription',
            ],
            'billing_mode' => [
                'type' => 'flexible',
            ],
            'off_session' => $hasCustomer ? null : true,
            'description' => $model->getDescription(),
            'trial_end' => $hasTrial ? $startAt->getTimestamp() : null,
            'trial_settings' => $hasTrial && null === $method ? [
                'end_behavior' => [
                    'missing_payment_method' => 'cancel',
                ],
            ] : null,
            'metadata' => [
                NotifyHandler::MERCHANT_REFERENCE => $context->merchantReference(),
            ],
        ], static fn (mixed $value): bool => null !== $value && '' !== $value), $idempotencyKey);

        $state = $context->state();
        $state[StripeSubscriptions::SUBSCRIPTION] = $subscription->id;
        $setup = $subscription->pending_setup_intent ?? null;

        if ($setup instanceof SetupIntent) {
            StripeState::writeSetup($state, $setup);
            // Its webhook names only the setup intent, and this is what leads it back to the subscription.
            $this->api->client()->setupIntents->update($setup->id, [
                'metadata' => [
                    NotifyHandler::MERCHANT_REFERENCE => $context->merchantReference(),
                ],
            ]);
        }

        return $subscription;
    }

    /**
     * @throws ApiErrorException
     */
    private function price(SubscriptionInterface $model, ?string $idempotencyKey): string
    {
        $plan = $model->getPlanReference();
        $money = $model->getMoney();
        $interval = $model->getInterval();

        if (null !== $plan || null === $money || null === $interval) {
            return (string) $plan;
        }

        return $this->api->client()->prices->create([
            'currency' => strtolower($money->getCurrency()->getCode()),
            'unit_amount' => (int) $money->getAmount(),
            'recurring' => [
                'interval' => $interval->unit->value,
                'interval_count' => $interval->count,
            ],
            'product_data' => [
                'name' => $model->getDescription() ?: 'Subscription',
            ],
        ], StripeApi::options(null === $idempotencyKey ? null : $idempotencyKey . '-price'))->id;
    }

    /**
     * @throws ApiErrorException
     */
    private function unfinished(Subscription $subscription, ?string $returnUrl): SubscriptionResult
    {
        $invoice = null;
        $intent = $subscription->pending_setup_intent ?? null;

        if (Subscription::STATUS_INCOMPLETE === $subscription->status) {
            $invoice = $this->subscriptions->invoice((string) $subscription->latest_invoice);
            $intent = StripeSubscriptions::intent($invoice);
        }

        // Stripe is still processing the payment, and reports how it ended by webhook.
        if (null === $returnUrl || ($intent instanceof PaymentIntent || $intent instanceof SetupIntent) && ! StripeJsPage::isNeededFor($intent)) {
            return SubscriptionResult::updated(StripeSubscriptions::details($subscription));
        }

        return SubscriptionResult::pending(
            $intent instanceof SetupIntent
                ? $this->page->setup($returnUrl, $intent->client_secret, $intent->last_setup_error ?? null)
                : $this->page->payment($returnUrl, $invoice->confirmation_secret->client_secret ?? $intent->client_secret ?? null, $intent->last_payment_error ?? null)
        );
    }

    /**
     * @throws ApiErrorException
     */
    private function finished(Context $context, Subscription $subscription): SubscriptionResult
    {
        $result = SubscriptionResult::active(StripeSubscriptions::details($subscription));
        $method = StripeSubscriptions::storedPaymentMethod($context, $subscription);

        if ($method instanceof StoredPaymentMethodDetails) {
            $result = $result->withStoredPaymentMethod($method);
        }

        $invoice = $subscription->latest_invoice ?? null;
        $renewal = is_string($invoice) ? StripeSubscriptions::renewal($this->subscriptions->invoice($invoice)) : null;

        return $renewal instanceof Renewal && $renewal->isFirst && PaymentStatus::Failed !== $renewal->status ? $result->withRenewal($renewal) : $result;
    }

    private static function misconfigured(string $message): SubscriptionResult
    {
        return SubscriptionResult::failed(new Failure(FailureReason::Configuration, message: $message));
    }
}
