<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Handler\Context;
use Payum\Core\Handler\StoredCredential;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Security\TokenInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use function strtolower;

/**
 * Finds out where a payment is, and shows the page while the customer still has to pay.
 */
final class StripeJsPayments
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripePayments $payments,
        private readonly StripeJsPage $page,
    ) {
    }

    /**
     * @param StripePayments::CAPTURE|StripePayments::AUTHORIZE $captureMethod
     *
     * @throws ApiErrorException
     */
    public function pay(Context $context, string $captureMethod): PaymentIntent|RenderTemplate
    {
        $id = StripeState::intentId($context->state());

        if (null === $id) {
            return $this->start($context, $captureMethod, $context->idempotencyKey());
        }

        $intent = $this->api->retrieveIntent($id);
        $hasCustomer = $context->token() instanceof TokenInterface;

        if (PaymentIntent::STATUS_CANCELED === $intent->status) {
            // The key of the first try would make Stripe answer with the intent that was canceled.
            return $hasCustomer || $this->hasStoredMethod($context) ? $this->start($context, $captureMethod) : $intent;
        }

        if (! StripeJsPage::isNeededFor($intent)) {
            return $intent;
        }

        $canCharge = PaymentIntent::STATUS_REQUIRES_CONFIRMATION === $intent->status
            || (! $hasCustomer && PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD === $intent->status);

        if ($canCharge && $this->hasStoredMethod($context)) {
            // The same intent, so that a page the customer left open cannot pay on top of it.
            return $this->payments->charge($context, $captureMethod, null, $intent);
        }

        if (! $hasCustomer) {
            return $intent;
        }

        $error = $intent->last_payment_error ?? null;
        $intent = $this->withCurrentAmount($context, $intent);
        StripePayments::write($context, $intent);

        return $this->page->payment($this->page->returnUrl($context), $intent->client_secret, $error);
    }

    /**
     * @param StripePayments::CAPTURE|StripePayments::AUTHORIZE $captureMethod
     *
     * @throws ApiErrorException
     */
    private function start(Context $context, string $captureMethod, ?string $idempotencyKey = null): PaymentIntent|RenderTemplate
    {
        if ($this->hasStoredMethod($context)) {
            return $this->payments->charge($context, $captureMethod);
        }

        $returnUrl = $this->page->returnUrl($context);
        $intent = $this->api->createIntent($this->payments->params($context, $captureMethod) + [
            'automatic_payment_methods' => [
                'enabled' => true,
            ],
        ], $idempotencyKey);
        StripePayments::write($context, $intent);

        return $this->page->payment($returnUrl, $intent->client_secret);
    }

    /**
     * @throws ApiErrorException
     */
    private function withCurrentAmount(Context $context, PaymentIntent $intent): PaymentIntent
    {
        $amount = $context->amount();

        if (null === $amount || ((int) $amount->getAmount() === $intent->amount && strtolower($amount->getCurrency()->getCode()) === $intent->currency)) {
            return $intent;
        }

        return $this->api->client()->paymentIntents->update($intent->id, [
            'amount' => (int) $amount->getAmount(),
            'currency' => strtolower($amount->getCurrency()->getCode()),
            'expand' => ['latest_charge'],
        ]);
    }

    private function hasStoredMethod(Context $context): bool
    {
        $credential = $context->storedCredential();

        return $credential instanceof StoredCredential && ! $credential->isFirst;
    }
}
