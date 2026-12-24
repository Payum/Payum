<?php

declare(strict_types=1);

namespace Payum\Stripe;

use League\Uri\Uri;
use Payum\Core\Config\GatewayConfig;
use Payum\Core\DI\ContainerConfiguration;
use Payum\Core\Exception\LogicException;
use Payum\Core\Gateway\Capability;
use Payum\Core\Gateway\DeclaresActions;
use Payum\Core\Gateway\DeclaresCapabilities;
use Payum\Core\Gateway\DeclaresTemplates;
use Payum\Core\Gateway\GatewayInterface;
use Payum\Core\Metadata\Logo;
use Payum\Core\Metadata\Logo\Url;
use Payum\Stripe\Action\Api\SendApiRequestAction;
use Payum\Stripe\Action\GetCreditCardTokenAction;
use Payum\Stripe\Action\StatusAction;
use Payum\Stripe\Handler\CancelHandler;
use Payum\Stripe\Handler\NotifyHandler;
use Payum\Stripe\Handler\RefundHandler;
use Payum\Stripe\Handler\SyncHandler;
use Psr\Container\ContainerInterface;
use function get_debug_type;
use function sprintf;

/**
 * What the Stripe gateways have in common. Each one adds how it collects the payment.
 */
abstract class AbstractStripeGateway implements GatewayInterface, DeclaresActions, DeclaresCapabilities, DeclaresTemplates, ContainerConfiguration
{
    public function logo(): Logo
    {
        return Url::create('https://images.stripeassets.com/fzn2n1nzq965/HTTOloNPhisV9P4hlMPNA/cacf1bb88b9fc492dfad34378d844280/Stripe_icon_-_square.svg');
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://stripe.com');
    }

    public function handlers(): array
    {
        return [
            RefundHandler::class,
            CancelHandler::class,
            SyncHandler::class,
            NotifyHandler::class,
        ];
    }

    public function capabilities(): array
    {
        return [Capability::PartialRefund, Capability::MultiCurrency];
    }

    /**
     * Answers the 1.x requests that have no command, and status requests for payments made before the upgrade.
     */
    public function actions(): array
    {
        return [StatusAction::class, GetCreditCardTokenAction::class, SendApiRequestAction::class];
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumStripe' => __DIR__ . '/Resources/views',
        ];
    }

    public function configureContainer(): array
    {
        return [
            StripeConfig::class => self::config(...),
            Keys::class => static function (ContainerInterface $container): Keys {
                $config = self::config($container);

                return new Keys($config->publishableKey, $config->secretKey);
            },
        ];
    }

    private static function config(ContainerInterface $container): StripeConfig
    {
        $config = $container->get(GatewayConfig::class);

        if (! $config instanceof StripeConfig) {
            throw new LogicException(sprintf('A Stripe gateway needs a %s, but %s was registered.', StripeConfig::class, get_debug_type($config)));
        }

        return $config;
    }
}
