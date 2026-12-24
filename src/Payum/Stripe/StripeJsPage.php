<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Security\TokenInterface;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use Stripe\StripeObject;
use function in_array;
use function str_ends_with;

/**
 * The page with the Payment Element.
 */
final class StripeJsPage
{
    public const TEMPLATE = '@PayumStripe/payment_element.html.twig';

    public function __construct(
        private readonly StripeApi $api,
    ) {
    }

    public function setup(string $returnUrl, ?string $clientSecret, ?StripeObject $error = null): RenderTemplate
    {
        return $this->show($returnUrl, $clientSecret, 'setup', $error);
    }

    /**
     * Where Stripe sends the customer back to. Read it before creating anything at Stripe, because it throws.
     */
    public function returnUrl(Context $context): string
    {
        $token = $context->token();

        if (! $token instanceof TokenInterface) {
            throw new LogicException('Stripe.js needs a page to show the customer. Run the command from a token, or give the payment a stored payment method that Stripe can charge without the customer.');
        }

        return $token->getTargetUrl();
    }

    /**
     * @param StripeObject|null $error the error of the last attempt, for the customer to read
     */
    public function payment(string $returnUrl, ?string $clientSecret, ?StripeObject $error = null): RenderTemplate
    {
        return $this->show($returnUrl, $clientSecret, 'payment', $error);
    }

    /**
     * Whether the customer still has something to do on the page. After choosing a voucher or a bank transfer
     * they pay outside it, though Stripe goes on asking for an action.
     */
    public static function isNeededFor(PaymentIntent|SetupIntent $intent): bool
    {
        $action = (string) ($intent->next_action->type ?? '');

        return match ($intent->status) {
            PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD, PaymentIntent::STATUS_REQUIRES_CONFIRMATION => true,
            PaymentIntent::STATUS_REQUIRES_ACTION => ! str_ends_with($action, '_display_details') && ! in_array($action, ['display_bank_transfer_instructions', 'verify_with_microdeposits'], true),
            default => false,
        };
    }

    private function show(string $returnUrl, ?string $clientSecret, string $mode, ?StripeObject $error): RenderTemplate
    {
        if (null === $clientSecret || '' === $clientSecret) {
            throw new LogicException('Stripe returned no client secret to show the payment page with.');
        }

        $message = null;

        if ($error instanceof StripeObject) {
            // Stripe writes only the messages of card errors for customers.
            $message = 'card_error' === ($error->type ?? null) ? ($error->message ?? null) : null;
            $message ??= 'That did not work. Try again, or use another payment method.';
        }

        return new RenderTemplate(self::TEMPLATE, [
            'publishableKey' => $this->api->publishableKey(),
            'clientSecret' => $clientSecret,
            'returnUrl' => $returnUrl,
            'mode' => $mode,
            'error' => $message,
        ]);
    }
}
