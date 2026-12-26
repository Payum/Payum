<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\NotifyCommand;
use Payum\Core\Exception\WebhookNotVerifiedException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\NotifyHandlerInterface;
use Payum\Core\Handler\WebhookEvent;
use Payum\Core\Model\StoredPaymentMethodInterface;
use Payum\Core\Model\SubscriptionInterface;
use Payum\Core\Result\NotifyResult;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePaymentMethod;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Payum\Stripe\StripeSubscriptions;
use Psr\Http\Message\ServerRequestInterface;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use Stripe\Subscription;
use function in_array;
use function str_starts_with;

final class NotifyHandler implements NotifyHandlerInterface
{
    /**
     * The metadata key that carries Payum's reference for the payment.
     */
    public const MERCHANT_REFERENCE = 'payum_reference';

    public function __construct(
        private readonly StripeApi $api,
        private readonly StripePayments $payments,
        private readonly StripeSubscriptions $subscriptions,
    ) {
    }

    public function verify(ServerRequestInterface $request): WebhookEvent
    {
        try {
            $event = $this->api->verifyEvent((string) $request->getBody(), $request->getHeaderLine('Stripe-Signature'))->toArray();
        } catch (SignatureVerificationException | UnexpectedValueException $e) {
            throw new WebhookNotVerifiedException('The Stripe-Signature header does not match the body.', 0, $e);
        }

        $object = $event['data']['object'] ?? [];

        return WebhookEvent::verified(
            $event,
            $event['id'],
            $event['type'],
            reference: match ($object['object'] ?? null) {
                PaymentIntent::OBJECT_NAME, SetupIntent::OBJECT_NAME, Subscription::OBJECT_NAME => $object['id'],
                Invoice::OBJECT_NAME => $object['parent']['subscription_details']['subscription'] ?? null,
                default => $object['payment_intent'] ?? null,
            },
            merchantReference: $object['metadata'][self::MERCHANT_REFERENCE]
                ?? $object['parent']['subscription_details']['metadata'][self::MERCHANT_REFERENCE]
                ?? null,
        );
    }

    public function handle(NotifyCommand $command, WebhookEvent $event, Context $context): NotifyResult
    {
        if (in_array($event->type, [Event::INVOICE_PAID, Event::INVOICE_PAYMENT_FAILED], true) || str_starts_with((string) $event->type, 'customer.subscription.')) {
            return $this->subscriptions->notify($event, $context);
        }

        if (Event::SETUP_INTENT_SUCCEEDED === $event->type) {
            return $this->handleSetup($event, $context);
        }

        if (null === $event->reference || ! (str_starts_with((string) $event->type, 'payment_intent.') || str_starts_with((string) $event->type, 'charge.'))) {
            return NotifyResult::ignored();
        }

        if (null === $context->payment()) {
            // Stripe reports every payment on the account here, including those Payum did not make.
            return null === $event->merchantReference ? NotifyResult::ignored() : NotifyResult::retry();
        }

        $state = $context->state();
        $known = StripeState::intentId($state);

        if (null === $known ? $event->merchantReference !== $context->merchantReference() : $known !== $event->reference) {
            return NotifyResult::ignored();
        }

        // The invoice's own events report whether a charge on a subscription went through.
        if (null !== StripeState::invoiceId($state) && ! str_starts_with((string) $event->type, 'charge.refund') && ! str_starts_with((string) $event->type, 'charge.dispute.')) {
            return NotifyResult::ignored();
        }

        // Stripe does not deliver events in order, so the payment is read again instead of taken from the event.
        $intent = $this->api->retrieveIntent($event->reference);
        StripeState::writeIntent($state, $intent, $context->payment()->getTotalAmount(), $context->payment()->getCurrencyCode());

        if (str_starts_with((string) $event->type, 'charge.dispute.')) {
            StripeState::writeDispute($state, $event->payload['data']['object']['status']);
        }

        return $this->payments->withSavedMethod(NotifyResult::handled(
            StripeState::status($state),
            transactionId: $intent->id,
            failure: StripeFailure::fromIntent($intent),
        ), $context, $intent);
    }

    private function handleSetup(WebhookEvent $event, Context $context): NotifyResult
    {
        $subject = $context->subject();

        if (null === $subject) {
            return null === $event->merchantReference ? NotifyResult::ignored() : NotifyResult::retry();
        }

        $known = StripeState::setup($context->state());

        if (null === $event->reference || null === $known || $known['id'] !== $event->reference) {
            return NotifyResult::ignored();
        }

        if ($subject instanceof SubscriptionInterface) {
            $id = StripeSubscriptions::id($subject);

            return null === $id ? NotifyResult::ignored() : $this->subscriptions->report($context, $id);
        }

        // A late delivery must not bring back a method that was deleted after it was saved.
        if (! $subject instanceof StoredPaymentMethodInterface || null !== $subject->getReference()) {
            return NotifyResult::ignored();
        }

        $setup = $this->api->retrieveSetup($event->reference);
        $method = SetupIntent::STATUS_SUCCEEDED === $setup->status ? StripePaymentMethod::fromSetup($setup) : null;
        StripeState::writeSetup($context->state(), $setup);

        return $method instanceof StoredPaymentMethodDetails
            ? NotifyResult::handled(transactionId: $setup->id)->withStoredPaymentMethod($method)
            : NotifyResult::ignored();
    }
}
