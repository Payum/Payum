<?php

declare(strict_types=1);

namespace Payum\Stripe;

use Composer\InstalledVersions;
use Payum\Core\Bridge\Spl\ArrayObject;
use Stripe\ApiResource;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;
use function class_exists;

/**
 * Sends what the 1.x requests carry.
 *
 * @internal
 *
 * @deprecated since 2.0, removed in 3.0. Use StripeApi::client() instead.
 */
final class LegacyApi
{
    /**
     * @param callable(array<string, mixed>): ApiResource $send
     */
    public static function send(Keys $keys, ArrayObject $model, callable $send): void
    {
        $version = Stripe::getApiVersion();

        Stripe::setApiKey($keys->getSecretKey());
        // The SDK pins an API version that no longer takes the parameters 1.x sends. When it is empty the header is not sent, and Stripe uses
        // the version the merchant's account is on.
        Stripe::setApiVersion('');

        if (class_exists(InstalledVersions::class)) {
            Stripe::setAppInfo(
                Constants::PAYUM_STRIPE_APP_NAME,
                InstalledVersions::getVersion('stripe/stripe-php'),
                Constants::PAYUM_URL
            );
        }

        try {
            $model->replace($send($model->toUnsafeArrayWithoutLocal())->toArray());
        } catch (ApiErrorException $e) {
            // Null when Stripe never answered, which says nothing about the payment.
            $model->replace($e->getJsonBody() ?? throw $e);
        } finally {
            Stripe::setApiVersion($version);
        }
    }
}
