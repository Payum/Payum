<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\NotifyCommand;
use Payum\Core\Exception\WebhookNotVerifiedException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\NotifyHandlerInterface;
use Payum\Core\Handler\WebhookEvent;
use Payum\Core\Result\NotifyResult;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeState;
use Psr\Http\Message\ServerRequestInterface;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\PaymentIntent;
use function str_starts_with;

final class NotifyHandler implements NotifyHandlerInterface
{
    /**
     * The metadata key that carries Payum's reference for the payment.
     */
    public const MERCHANT_REFERENCE = 'payum_reference';

    public function __construct(
        private readonly StripeApi $api,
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
            reference: PaymentIntent::OBJECT_NAME === ($object['object'] ?? null) ? $object['id'] : ($object['payment_intent'] ?? null),
            merchantReference: $object['metadata'][self::MERCHANT_REFERENCE] ?? null,
        );
    }

    public function handle(NotifyCommand $command, WebhookEvent $event, Context $context): NotifyResult
    {
        if (null === $event->reference || ! (str_starts_with((string) $event->type, 'payment_intent.') || str_starts_with((string) $event->type, 'charge.'))) {
            return NotifyResult::ignored();
        }

        if (null === $context->payment()) {
            // Stripe reports every payment on the account here, including those Payum did not make.
            return null === $event->merchantReference ? NotifyResult::ignored() : NotifyResult::retry();
        }

        $state = $context->state();
        $known = StripeState::intentId($state);

        // The intent that takes the place of the known one has an id nobody recorded yet.
        $isUnknown = $known !== $event->reference;

        if ($isUnknown && ((null !== $known && null === StripeState::replacement($state)) || $event->merchantReference !== $context->merchantReference())) {
            return NotifyResult::ignored();
        }

        // Stripe does not deliver events in order, so the payment is read again instead of taken from the event.
        $intent = $this->api->retrieveIntent($event->reference);

        if ($isUnknown && null !== $known && PaymentIntent::STATUS_CANCELED === $intent->status) {
            // An older attempt, given up before the known one.
            return NotifyResult::ignored();
        }

        StripeState::writeIntent($state, $intent, $context->payment()->getTotalAmount(), $context->payment()->getCurrencyCode());

        if (str_starts_with((string) $event->type, 'charge.dispute.')) {
            StripeState::writeDispute($state, $event->payload['data']['object']['status']);
        }

        return NotifyResult::handled(
            StripeState::status($state),
            transactionId: $intent->id,
            failure: StripeFailure::fromIntent($intent),
        );
    }
}
