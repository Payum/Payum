<?php

declare(strict_types=1);

namespace Payum\Nano\Tests;

use Http\Mock\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\SyncCommand;
use Payum\Core\Exception\InvalidArgumentException;
use Payum\Core\Gateway\Capability;
use Payum\Core\Handler\HandlerMap;
use Payum\Core\Model\Payment;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Poll;
use Payum\Core\Result\PaymentStatus;
use Payum\Nano\NanoConfig;
use Payum\Nano\NanoDetails;
use Payum\Nano\NanoGateway;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use function json_decode;
use function uniqid;

final class NanoGatewayTest extends TestCase
{
    private const ACCOUNT = NanoAddressTest::VALID;

    private const RPC_URL = 'https://node.example/rpc';

    public function testConfigAndGatewayNameEachOther(): void
    {
        $this->assertSame(NanoConfig::class, (new NanoGateway())->configClass());
        $this->assertSame(NanoGateway::class, (new NanoConfig(self::ACCOUNT))->getGatewayClass());
    }

    public function testHandlersImplyTheirCapabilities(): void
    {
        $capabilities = HandlerMap::fromHandlers((new NanoGateway())->handlers())->capabilities();

        $this->assertEqualsCanonicalizing([Capability::Capture, Capability::Sync], $capabilities);
    }

    public function testConfigShouldRefuseAnInvalidAccount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NanoConfig('nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr4');
    }

    public function testCaptureWithoutANodeShouldLeaveThePaymentPendingWithAPaymentUri(): void
    {
        $payment = $this->payment(1500000);

        $result = $this->payum(new NanoConfig(self::ACCOUNT))->getGateway('nano')->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Pending, $result->status);
        $this->assertNull($result->next);

        $details = $payment->getDetails();
        $this->assertSame('1500000000000000000000000000000', $details[NanoDetails::AMOUNT_RAW]);
        $this->assertSame('nano:' . self::ACCOUNT . '?amount=1500000000000000000000000000000', $details[NanoDetails::URI]);
        $this->assertSame(NanoDetails::STATUS_PENDING, $details[NanoDetails::STATUS]);
    }

    public function testCaptureShouldFailAPaymentInAnotherCurrency(): void
    {
        $payment = $this->payment(100, 'EUR');

        $result = $this->payum(new NanoConfig(self::ACCOUNT))->getGateway('nano')->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Failed, $result->status);
        $this->assertSame(FailureReason::Configuration, $result->failure?->reason);
        $this->assertArrayNotHasKey(NanoDetails::URI, $payment->getDetails());
    }

    public function testCaptureShouldFailAnAmountAboveWhatAnAccountCanHold(): void
    {
        $result = $this->payum(new NanoConfig(self::ACCOUNT))->getGateway('nano')->execute(CaptureCommand::forPayment($this->payment(340282366920939)));

        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    // The node is mocked: these tests show how the gateway reads a node's answer, not how a real node answers.
    public function testCaptureShouldCaptureWhenTheNodeHoldsAReceivableBlockForAtLeastTheAmount(): void
    {
        $client = $this->node('{"blocks":{"000D1BAEC8EC208142C99059B393051BAC8380F9B5A2E6B2489A277D81789F3F":"1500000000000000000000000000001"}}');
        $payment = $this->payment(1500000);

        $result = $this->payum(new NanoConfig(self::ACCOUNT, self::RPC_URL), $client)->getGateway('nano')->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('000D1BAEC8EC208142C99059B393051BAC8380F9B5A2E6B2489A277D81789F3F', $result->transactionId);
        $this->assertSame(NanoDetails::STATUS_CAPTURED, $payment->getDetails()[NanoDetails::STATUS]);

        $request = $client->getLastRequest();
        $this->assertNotFalse($request);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(self::RPC_URL, (string) $request->getUri());
        $this->assertSame([
            'action' => 'receivable',
            'account' => self::ACCOUNT,
            'threshold' => '1500000000000000000000000000000',
            'count' => '100',
        ], json_decode((string) $request->getBody(), true));
    }

    public function testCaptureShouldStayPendingWhenTheReceivableBlockIsShort(): void
    {
        $client = $this->node('{"blocks":{"000D1BAEC8EC208142C99059B393051BAC8380F9B5A2E6B2489A277D81789F3F":"1499999999999999999999999999999"}}');
        $payment = $this->payment(1500000);

        $result = $this->payum(new NanoConfig(self::ACCOUNT, self::RPC_URL), $client)->getGateway('nano')->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Pending, $result->status);
        $this->assertInstanceOf(Poll::class, $result->next);
    }

    public function testCaptureShouldStayPendingWhenNothingIsReceivable(): void
    {
        $payment = $this->payment(1500000);

        $result = $this->payum(new NanoConfig(self::ACCOUNT, self::RPC_URL), $this->node('{"blocks":""}'))->getGateway('nano')->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Pending, $result->status);
        $this->assertSame(NanoDetails::STATUS_PENDING, $payment->getDetails()[NanoDetails::STATUS]);
    }

    public function testSyncShouldCaptureAPendingPaymentOnceTheNodeHoldsTheAmount(): void
    {
        $client = $this->node('{"blocks":""}');
        $client->addResponse((new Psr17Factory())->createResponse(200)->withBody((new Psr17Factory())->createStream('{"blocks":{"ABC":"1500000000000000000000000000000"}}')));
        $payum = $this->payum(new NanoConfig(self::ACCOUNT, self::RPC_URL), $client);
        $payment = $this->payment(1500000);

        $this->assertSame(PaymentStatus::Pending, $payum->getGateway('nano')->execute(CaptureCommand::forPayment($payment))->status);

        $result = $payum->getGateway('nano')->execute(SyncCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('ABC', $result->transactionId);
    }

    /**
     * @return Payum<object>
     */
    private function payum(NanoConfig $config, ?ClientInterface $client = null): Payum
    {
        $builder = (new PayumBuilder())->addDefaultStorages();

        if ($client instanceof ClientInterface) {
            $builder->addGlobalService(ClientInterface::class, $client);
        }

        return $builder->registerGateway('nano', $config)->getPayum();
    }

    private function node(string $answer): Client
    {
        $factory = new Psr17Factory();
        $client = new Client($factory);
        $client->addResponse($factory->createResponse(200)->withBody($factory->createStream($answer)));

        return $client;
    }

    private function payment(int $totalAmount, string $currency = 'XNO'): Payment
    {
        $payment = new Payment();
        $payment->setNumber(uniqid());
        $payment->setCurrencyCode($currency);
        $payment->setTotalAmount($totalAmount);

        return $payment;
    }
}
