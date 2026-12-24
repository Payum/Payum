<?php

declare(strict_types=1);

namespace Payum\Stripe\Handler;

use Payum\Core\Command\SavePaymentMethodCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\SavePaymentMethodHandlerInterface;
use Payum\Core\Result\SavePaymentMethodResult;
use Payum\Core\Result\StoredPaymentMethodStatus;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripeFailure;
use Payum\Stripe\StripeJsPage;
use Payum\Stripe\StripePaymentMethod;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Stripe\Exception\ApiErrorException;
use Stripe\SetupIntent;

final class JsSavePaymentMethodHandler implements SavePaymentMethodHandlerInterface
{
    public function __construct(
        private readonly StripeApi $api,
        private readonly StripeJsPage $page,
        private readonly StripePayments $payments,
    ) {
    }

    public function handle(SavePaymentMethodCommand $command, Context $context): SavePaymentMethodResult
    {
        $returnUrl = $this->page->returnUrl($context);
        $state = $context->state();
        $known = StripeState::setup($state);

        try {
            $setup = null === $known ? null : $this->api->retrieveSetup($known['id']);
            $deleted = StoredPaymentMethodStatus::Revoked === $context->storedPaymentMethod()?->getStatus() && SetupIntent::STATUS_SUCCEEDED === ($known['status'] ?? null);

            if (null === $setup || $deleted || SetupIntent::STATUS_CANCELED === $setup->status) {
                $setup = $this->api->createSetup([
                    'customer' => $this->payments->customer($context) ?? throw new LogicException('Stripe saves a payment method on a customer. Give the stored payment method a customer first.'),
                    'usage' => 'off_session',
                    'automatic_payment_methods' => [
                        'enabled' => true,
                    ],
                    'metadata' => [
                        NotifyHandler::MERCHANT_REFERENCE => $context->merchantReference(),
                    ],
                ], null === $setup ? $context->idempotencyKey() : null);
            }
        } catch (ApiErrorException $e) {
            return SavePaymentMethodResult::failed(StripeFailure::fromException($e));
        }

        StripeState::writeSetup($state, $setup);

        if (SetupIntent::STATUS_SUCCEEDED === $setup->status) {
            return SavePaymentMethodResult::saved(
                StripePaymentMethod::fromSetup($setup) ?? throw new LogicException('Stripe saved the payment method but did not say which one.'),
                $setup->id,
            );
        }

        return StripeJsPage::isNeededFor($setup)
            ? SavePaymentMethodResult::pending($this->page->setup($returnUrl, $setup->client_secret, $setup->last_setup_error ?? null))
            : SavePaymentMethodResult::accepted($setup->id);
    }
}
