<?php

declare(strict_types=1);

namespace Payum\Nano\Handler;

use Payum\Core\Command\SyncCommand;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\SyncHandlerInterface;
use Payum\Core\Result\SyncResult;
use Payum\Nano\NanoApi;
use Payum\Nano\NanoConfig;
use Payum\Nano\NanoDetails;

final class SyncHandler implements SyncHandlerInterface
{
    public function __construct(
        private readonly NanoConfig $config,
        private readonly NanoApi $api,
    ) {
    }

    public function handle(SyncCommand $command, Context $context): SyncResult
    {
        $state = $context->state();

        if (
            null !== $this->config->rpcUrl
            && NanoDetails::STATUS_PENDING === $state[NanoDetails::STATUS]
            && null !== $block = $this->api->findReceivable((string) $state[NanoDetails::AMOUNT_RAW])
        ) {
            $state[NanoDetails::STATUS] = NanoDetails::STATUS_CAPTURED;
            $state[NanoDetails::BLOCK] = $block;
        }

        return SyncResult::synced(NanoDetails::status($state), $state[NanoDetails::BLOCK]);
    }
}
