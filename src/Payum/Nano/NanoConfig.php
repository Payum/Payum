<?php

declare(strict_types=1);

namespace Payum\Nano;

use Payum\Core\Config\GatewayConfig;
use Payum\Core\Exception\InvalidArgumentException;
use function sprintf;

final class NanoConfig implements GatewayConfig
{
    /**
     * @param string $account the merchant's nano_ address, which every payment is sent to
     * @param string|null $rpcUrl a Nano node's RPC endpoint, asked whether a payment has arrived. Without one,
     *                            a captured payment stays pending until the application confirms it
     */
    public function __construct(
        public readonly string $account,
        public readonly ?string $rpcUrl = null,
    ) {
        if (! NanoAddress::isValid($account)) {
            throw new InvalidArgumentException(sprintf('%s is not a valid Nano address.', $account));
        }
    }

    public function getGatewayClass(): string
    {
        return NanoGateway::class;
    }
}
