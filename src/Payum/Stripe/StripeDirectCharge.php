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
use Payum\Core\Result\PaymentStatus;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use function array_filter;
use function bin2hex;
use function get_debug_type;
use function hash;
use function is_array;
use function random_bytes;
use function sprintf;
use function strcasecmp;
use function substr;

/**
 * Brings the PaymentIntent of a payment as far as it goes, starting it with the first payment method there is:
 * the command's, the stored one the payment is linked to, then the payment's own card.
 */
final class StripeDirectCharge
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripePayments $payments,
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
     * @throws ApiErrorException
     */
    public function intent(CaptureCommand|AuthorizeCommand $command, Context $context): PaymentIntent
    {
        $state = $context->state();
        $id = StripeState::intentId($state);

        if (null === $id) {
            return $this->start($command, $context, $this->method($command, $context, $context->idempotencyKey()), $context->idempotencyKey());
        }

        $seen = $state[StripeState::INTENT]['status'];
        $intent = $this->api->retrieveIntent($id);
        $retry = $this->bringsAnotherMethod($command, $context, $intent);
        // The connection was lost while this intent was being replaced.
        $resume = $seen === $intent->status && is_array(StripeState::replacement($state));

        switch ($intent->status) {
            case PaymentIntent::STATUS_REQUIRES_CAPTURE:
                return $command instanceof CaptureCommand ? $this->api->captureIntent(
                    $id,
                    null === $command->amount ? null : (int) $context->amount()?->getAmount(),
                    $context->idempotencyKey(),
                ) : $intent;
            case PaymentIntent::STATUS_REQUIRES_ACTION:
                if (! $retry && ! self::hasChanged($context)) {
                    return $intent;
                }

                // A customer who comes back after the amount changed brings no method with them.
                $previous = $intent->payment_method ?? null;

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

                return $this->replace($command, $context, $intent, $retry, $previous instanceof PaymentMethod ? $previous->id : $previous);
            case PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD:
                // The customer has to hear that their attempt failed before the stored method is tried again. A
                // webhook may have recorded the failure before they are back.
                $reported = $seen === $intent->status && ! isset($context->httpRequest()->getQueryParams()['payment_intent']);

                return $retry || $resume || ($reported && null !== $context->storedPaymentMethod()?->getReference())
                    ? $this->replace($command, $context, $intent, $retry)
                    : $intent;
            case PaymentIntent::STATUS_CANCELED:
                return $retry || $resume ? $this->replace($command, $context, $intent, $retry) : $intent;
            default:
                return $intent;
        }
    }

    /**
     * @param string|null $previous the method to use when there is no other
     *
     * @throws ApiErrorException
     */
    private function replace(CaptureCommand|AuthorizeCommand $command, Context $context, PaymentIntent $intent, bool $retry, ?string $previous = null): PaymentIntent
    {
        $state = $context->state();
        $started = StripeState::replacement($state) ?: null;
        $key = $context->idempotencyKey();
        $isSame = ! $retry || (null !== $started && $command->paymentMethod instanceof TokenizedMethod && $command->paymentMethod->reference() === $started['method']);

        $key = match (true) {
            // Under the caller's own key Stripe could answer with the intent that is replaced.
            null !== $key => hash('sha256', $intent->id . ' ' . $key),
            $isSame && null !== $started => $started['key'],
            default => bin2hex(random_bytes(32)),
        };
        $previous = $started['method'] ?? $previous;

        StripeState::writeReplacement($state, $intent, [
            'key' => $key,
            'method' => $previous,
        ]);

        try {
            $method = $this->method($command, $context, $key, $previous);
            StripeState::writeReplacement($state, $intent, [
                'key' => $key,
                'method' => $method,
            ]);

            return $this->start($command, $context, $method, $key);
        } catch (CardException | InvalidRequestException $e) {
            if ($e instanceof RateLimitException) {
                throw $e;
            }

            StripeState::writeReplacement($state, $intent, false);

            // Stripe can refuse to take a method a second time that was never saved. The customer then has to
            // give one again.
            return $e instanceof InvalidRequestException && ! $retry && PaymentIntent::STATUS_CANCELED === $intent->status ? $intent : throw $e;
        }
    }

    /**
     * @throws ApiErrorException
     */
    private function start(CaptureCommand|AuthorizeCommand $command, Context $context, ?string $method, ?string $idempotencyKey): PaymentIntent
    {
        return $this->payments->charge(
            $context,
            $command instanceof CaptureCommand ? StripePayments::CAPTURE : StripePayments::AUTHORIZE,
            $method,
            $idempotencyKey,
        );
    }

    /**
     * @return string|null null for the payment's stored method
     *
     * @throws ApiErrorException
     */
    private function method(CaptureCommand|AuthorizeCommand $command, Context $context, ?string $idempotencyKey, ?string $previous = null): ?string
    {
        if (null !== $command->paymentMethod) {
            return $command->paymentMethod instanceof TokenizedMethod
                ? $command->paymentMethod->reference()
                : throw new LogicException(sprintf('Stripe Direct charges a %s, and got a %s.', TokenizedMethod::class, get_debug_type($command->paymentMethod)));
        }

        if (null !== $context->storedPaymentMethod()?->getReference()) {
            return null;
        }

        $card = self::card($context);

        if ($card instanceof CreditCardInterface) {
            return $this->tokenize($card, $idempotencyKey);
        }

        if (null !== $previous) {
            return $previous;
        }

        throw new LogicException('There is no payment method to charge. Pass one to the command as its paymentMethod, or link the payment to a stored payment method.');
    }

    private function bringsAnotherMethod(CaptureCommand|AuthorizeCommand $command, Context $context, PaymentIntent $intent): bool
    {
        $current = $intent->payment_method ?? null;

        if ($command->paymentMethod instanceof TokenizedMethod) {
            return $command->paymentMethod->reference() !== ($current instanceof PaymentMethod ? $current->id : $current);
        }

        $card = null === $context->storedPaymentMethod()?->getReference() ? self::card($context) : null;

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

    private static function card(Context $context): ?CreditCardInterface
    {
        $card = $context->payment()?->getCreditCard();

        return $card instanceof CreditCardInterface && '' !== (string) $card->getNumber() ? $card : null;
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
            'idempotency_key' => hash('sha256', 'payment_method ' . $idempotencyKey),
        ])->id;
    }
}
