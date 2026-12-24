<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\NotifyCommand;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\NotifyHandlerInterface;
use Payum\Core\Handler\WebhookEvent;
use Payum\Core\Model\PaymentInterface;
use Payum\Core\Model\SubjectInterface;
use Payum\Core\Result\NotifyResult;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Stripe\StripeCheckoutSessions;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Psr\Http\Message\ServerRequestInterface;
use Stripe\Event;
use Stripe\PaymentIntent;
use function in_array;

final class CheckoutNotifyHandler implements NotifyHandlerInterface
{
    private const SESSION_EVENTS = [
        Event::CHECKOUT_SESSION_COMPLETED,
        Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
        Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED,
        Event::CHECKOUT_SESSION_EXPIRED,
    ];

    public function __construct(
        private readonly StripeCheckoutSessions $sessions,
        private readonly StripePayments $payments,
        private readonly NotifyHandler $notify,
    ) {
    }

    public function verify(ServerRequestInterface $request): WebhookEvent
    {
        return $this->notify->verify($request);
    }

    public function handle(NotifyCommand $command, WebhookEvent $event, Context $context): NotifyResult
    {
        if (in_array($event->type, self::SESSION_EVENTS, true)) {
            return $this->handleSession($event, $context);
        }

        $state = $context->payment() instanceof PaymentInterface ? $context->state() : null;

        // A payment tried on several sessions gets events about the PaymentIntent of each.
        if (null !== $state && null !== $event->reference && StripeState::hasUnfinishedSession($state)) {
            $this->sessions->read($state);

            if (StripeState::intentId($state) !== $event->reference) {
                return NotifyResult::ignored();
            }
        }

        return $this->notify->handle($command, $event, $context);
    }

    private function handleSession(WebhookEvent $event, Context $context): NotifyResult
    {
        if (! $context->subject() instanceof SubjectInterface) {
            // Stripe reports every session on the account here, including those Payum did not open.
            return null === $event->merchantReference ? NotifyResult::ignored() : NotifyResult::retry();
        }

        $state = $context->state();

        if (StripeState::sessionId($state) !== $event->payload['data']['object']['id']) {
            return NotifyResult::ignored();
        }

        if (! $context->payment() instanceof PaymentInterface) {
            return $this->handleSetup($context);
        }

        $intent = $this->sessions->read($state)->payment_intent ?? null;

        if (! $intent instanceof PaymentIntent) {
            return NotifyResult::handled(StripeState::status($state));
        }

        return $this->payments->withSavedMethod(NotifyResult::handled(
            StripeState::status($state),
            transactionId: $intent->id,
            failure: StripeFailure::fromIntent($intent),
        ), $context, $intent);
    }

    private function handleSetup(Context $context): NotifyResult
    {
        // Saving it a second time would bring back a method that was revoked since.
        if (! StripeState::hasUnfinishedSession($context->state())) {
            return NotifyResult::ignored();
        }

        $method = StripeCheckoutSessions::savedMethod($this->sessions->read($context->state()));

        return $method instanceof StoredPaymentMethodDetails
            ? NotifyResult::handled()->withStoredPaymentMethod($method)
            : NotifyResult::handled();
    }
}
