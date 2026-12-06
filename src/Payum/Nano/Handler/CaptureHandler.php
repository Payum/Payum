<?php

declare(strict_types=1);

namespace Payum\Nano\Handler;

use Payum\Core\Command\CaptureCommand;
use Payum\Core\Exception\InvalidArgumentException;
use Payum\Core\Exception\LogicException;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\Failure;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Poll;
use Payum\Core\Result\PaymentStatus;
use Payum\Nano\NanoAmount;
use Payum\Nano\NanoApi;
use Payum\Nano\NanoConfig;
use Payum\Nano\NanoDetails;
use function sprintf;

final class CaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly NanoConfig $config,
        private readonly NanoApi $api,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        if (null !== $command->amount) {
            throw new LogicException('The Nano gateway captures a payment in full.');
        }

        $state = $context->state();

        if (NanoDetails::STATUS_CAPTURED === $state[NanoDetails::STATUS]) {
            return CaptureResult::captured($state[NanoDetails::BLOCK]);
        }

        $money = $context->amount() ?? throw new LogicException('A Nano payment needs a total amount and a currency.');

        try {
            $raw = NanoAmount::toRaw($money);
        } catch (InvalidArgumentException $e) {
            $state[NanoDetails::STATUS] = NanoDetails::STATUS_FAILED;

            return CaptureResult::failed(new Failure(FailureReason::Configuration, message: $e->getMessage()), PaymentStatus::Failed);
        }

        $state[NanoDetails::ACCOUNT] = $this->config->account;
        $state[NanoDetails::AMOUNT_RAW] = $raw;
        $state[NanoDetails::URI] = sprintf('nano:%s?amount=%s', $this->config->account, $raw);

        if (null !== $this->config->rpcUrl && null !== $block = $this->api->findReceivable($raw)) {
            $state[NanoDetails::STATUS] = NanoDetails::STATUS_CAPTURED;
            $state[NanoDetails::BLOCK] = $block;

            return CaptureResult::captured($block);
        }

        $state[NanoDetails::STATUS] = NanoDetails::STATUS_PENDING;

        return CaptureResult::pending(null === $this->config->rpcUrl ? null : new Poll(5));
    }
}
