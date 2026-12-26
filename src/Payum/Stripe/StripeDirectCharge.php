<?php

declare(strict_types=1);

namespace Payum\Stripe;

use DateTimeInterface;
use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\PaymentMethod\TokenizedMethod;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Model\CreditCardInterface;
use Payum\Core\Model\PaymentInterface;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Template\CardForm;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use function array_filter;
use function get_debug_type;
use function sprintf;
use function strcasecmp;
use function substr;

/**
 * Brings the PaymentIntent of a payment as far as it goes, starting it with the first payment method there is:
 * the command's, the stored one the payment is linked to, the payment's own card, then the one the customer types
 * into the card form when the config turns it on.
 */
final class StripeDirectCharge
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripePayments $payments,
        private readonly CardForm $form,
        private readonly StripeDirectConfig $config,
    ) {
    }

    /**
     * Where a charge made by a 1.x gateway stands. Null when there is none, or it failed and the payment can be
     * taken again.
     */
    public static function legacyStatus(Context $context): ?PaymentStatus
    {
        $state = $context->state();

        if (null !== StripeState::intentId($state) || null === StripeState::legacyChargeId($state)) {
            return null;
        }

        $status = StripeState::status($state);

        return PaymentStatus::Failed === $status ? null : $status;
    }

    /**
     * @return PaymentIntent|RenderTemplate the template when the customer has to enter a card first
     *
     * @throws ApiErrorException
     */
    public function intent(CaptureCommand|AuthorizeCommand $command, Context $context): PaymentIntent|RenderTemplate
    {
        $card = $this->card($command, $context);
        $form = $card instanceof RenderTemplate ? $card : null;
        $card = $card instanceof RenderTemplate ? null : $card;
        $state = $context->state();
        $id = StripeState::intentId($state);

        if (null === $id) {
            return $this->charge($command, $context, $card, $form);
        }

        $seen = $state[StripeState::INTENT]['status'];
        $restart = $state[StripeState::INTENT]['restart'] ?? null;
        $intent = $this->api->retrieveIntent($id);
        $retry = $this->bringsAnotherMethod($command, $card, $intent);

        switch ($intent->status) {
            case PaymentIntent::STATUS_REQUIRES_CAPTURE:
                return $command instanceof CaptureCommand ? $this->api->captureIntent(
                    $id,
                    null === $command->amount ? null : (int) $context->amount()?->getAmount(),
                    $context->idempotencyKey(),
                ) : $intent;
            case PaymentIntent::STATUS_REQUIRES_CONFIRMATION:
                return $this->charge($command, $context, $card, $form, $intent, self::methodOf($intent));
            case PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD:
                // The customer has to hear that their attempt failed before the stored method is tried again. A
                // webhook may have recorded the failure before they are back.
                $reported = $seen === $intent->status && ! isset($context->httpRequest()->getQueryParams()['payment_intent']);

                if ($retry || ($reported && null !== $context->storedPaymentMethod()?->getReference())) {
                    return $this->charge($command, $context, $card, $form, $intent);
                }

                return $reported || isset($form->context['errors']) ? $form ?? $intent : $intent;
            case PaymentIntent::STATUS_REQUIRES_ACTION:
                if (! $retry && ! self::hasChanged($context)) {
                    return $intent;
                }

                // The method the customer turned away from is not charged again.
                $restart = $retry ? '' : (string) self::methodOf($intent);
                StripeState::writeRestart($state, $restart);

                try {
                    // The customer could still finish the first attempt and pay twice.
                    $intent = $this->api->cancelIntent($id);
                } catch (ApiErrorException $e) {
                    if ('payment_intent_unexpected_state' !== $e->getStripeCode()) {
                        throw $e;
                    }

                    $intent = $this->api->retrieveIntent($id);

                    return PaymentIntent::STATUS_REQUIRES_ACTION === $intent->status ? throw $e : $intent;
                }

                return $this->charge($command, $context, $card, $form, null, $restart);
            case PaymentIntent::STATUS_CANCELED:
                return null !== $restart ? $this->charge($command, $context, $card, $form, null, $restart) : $intent;
            default:
                return $intent;
        }
    }

    /**
     * @param RenderTemplate|null $form shown when there is no method that Stripe takes
     * @param PaymentIntent|null $intent the one to confirm, or null for a new one
     * @param string|null $previous the method to use when the customer brings no other
     *
     * @throws ApiErrorException
     */
    private function charge(CaptureCommand|AuthorizeCommand $command, Context $context, ?CreditCardInterface $card, ?RenderTemplate $form, ?PaymentIntent $intent = null, ?string $previous = null): PaymentIntent|RenderTemplate
    {
        $method = match (true) {
            $command->paymentMethod instanceof TokenizedMethod => $command->paymentMethod->reference(),
            null !== $command->paymentMethod => throw new LogicException(sprintf('Stripe Direct charges a %s, and got a %s.', TokenizedMethod::class, get_debug_type($command->paymentMethod))),
            $card instanceof CreditCardInterface => $this->tokenize($card, StripePayments::key($context, 'payment_method')),
            default => null,
        };
        $stored = $context->storedPaymentMethod()?->getReference();

        if (null === $method && null === $stored && ! $previous) {
            return $form ?? throw new LogicException('There is no payment method to charge. Pass one to the command as its paymentMethod, or link the payment to a stored payment method.');
        }

        try {
            return $this->payments->charge(
                $context,
                $command instanceof CaptureCommand ? StripePayments::CAPTURE : StripePayments::AUTHORIZE,
                $method ?? (null === $stored ? $previous : null),
                $intent,
            );
        } catch (InvalidRequestException $e) {
            // Stripe can refuse to take a method a second time that was never saved. The customer then has to
            // give one again.
            return null === $method && null === $stored && ! $e instanceof RateLimitException && $form instanceof RenderTemplate ? $form : throw $e;
        }
    }

    private static function methodOf(PaymentIntent $intent): ?string
    {
        $method = $intent->payment_method ?? null;

        return $method instanceof PaymentMethod ? $method->id : $method;
    }

    private function bringsAnotherMethod(CaptureCommand|AuthorizeCommand $command, ?CreditCardInterface $card, PaymentIntent $intent): bool
    {
        $current = $intent->payment_method ?? null;

        if ($command->paymentMethod instanceof TokenizedMethod) {
            return $command->paymentMethod->reference() !== self::methodOf($intent);
        }

        return $card instanceof CreditCardInterface && substr((string) $card->getNumber(), -4) !== ($current->card->last4 ?? null);
    }

    /**
     * Whether the payment is for something else than when the customer was asked to pay all of it. A charge for a
     * part stays what the customer agreed to.
     */
    private static function hasChanged(Context $context): bool
    {
        $payment = $context->payment();
        $started = $context->state()[StripeState::INTENT];

        return $payment instanceof PaymentInterface && ($started['total'] ?? null) === $started['amount'] && (
            (int) $payment->getTotalAmount() !== $started['total'] || 0 !== strcasecmp((string) $payment->getCurrencyCode(), $started['currency'])
        );
    }

    /**
     * The payment's own card, or what the customer did with the form. Null when there is another method, or no form
     * to show.
     */
    private function card(CaptureCommand|AuthorizeCommand $command, Context $context): CreditCardInterface|RenderTemplate|null
    {
        if (null !== $command->paymentMethod || null !== $context->storedPaymentMethod()?->getReference()) {
            return null;
        }

        $card = $context->payment()?->getCreditCard();

        if ($card instanceof CreditCardInterface && '' !== (string) $card->getNumber()) {
            return $card;
        }

        return $this->config->cardForm && $context->token() instanceof TokenInterface ? $this->form->submit($context->httpRequest()) : null;
    }

    /**
     * @throws ApiErrorException
     */
    private function tokenize(CreditCardInterface $card, ?string $idempotencyKey): string
    {
        /** @var DateTimeInterface|null $expireAt a card can be without one, whatever its interface says */
        $expireAt = $card->getExpireAt();

        if (null === $expireAt) {
            throw new LogicException('The card has no expiry date.');
        }

        return $this->api->client()->paymentMethods->create([
            'type' => PaymentMethod::TYPE_CARD,
            'card' => array_filter([
                'number' => $card->getNumber(),
                'exp_month' => (int) $expireAt->format('n'),
                'exp_year' => (int) $expireAt->format('Y'),
                'cvc' => $card->getSecurityCode(),
            ]),
            'billing_details' => array_filter([
                'name' => $card->getHolder(),
            ]),
        ], null === $idempotencyKey ? [] : [
            'idempotency_key' => $idempotencyKey,
        ])->id;
    }
}
