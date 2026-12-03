<?php

declare(strict_types=1);

namespace Payum\Paypal\Rest\Tests\Action;

use ArrayObject;
use Iterator;
use PayPal\Api\Payment as PaypalPayment;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Exception\UnsupportedApiException;
use Payum\Core\GatewayInterface;
use Payum\Core\Request\Capture;
use Payum\Core\Request\GetCurrency;
use Payum\Core\Security\GenericTokenFactoryInterface;
use Payum\Core\Security\TokenInterface;
use Payum\Paypal\Rest\Action\CaptureAction;
use Payum\Paypal\Rest\Model\PaymentDetails;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

final class CaptureActionTest extends TestCase
{
    public function testShouldSupportCaptureWithPaymentSdkModel(): void
    {
        $action = new CaptureAction();

        $model = new PaymentDetails();

        $request = new Capture($model);

        $this->assertTrue($action->supports($request));
    }

    public function testShouldSupportCaptureWithArrayObjectModel(): void
    {
        $action = new CaptureAction();

        $model = new ArrayObject();

        $request = new Capture($model);

        $this->assertTrue($action->supports($request));
    }

    public function testShouldNotSupportCapturePaymentSdkModel(): void
    {
        $action = new CaptureAction();

        $request = new Capture(new stdClass());

        $this->assertFalse($action->supports($request));
    }

    public function testThrowIfNotSupportedRequestGivenAsArgumentForExecute(): void
    {
        $this->expectException(RequestNotSupportedException::class);
        $action = new CaptureAction();

        $action->execute(new stdClass());
    }

    public function testShouldNotSupportNotCapture(): void
    {
        $action = new CaptureAction();

        $this->assertFalse($action->supports(new stdClass()));
    }

    public function testShouldSupportCapture(): void
    {
        $action = new CaptureAction();

        $request = new Capture($this->createMock(PaypalPayment::class));

        $this->assertTrue($action->supports($request));
        $this->assertTrue($action->supports(new Capture(new ArrayObject())));
    }

    public function testThrowIfNotSupportedApiContext(): void
    {
        $this->expectException(UnsupportedApiException::class);
        $action = new CaptureAction();

        $action->setApi(new stdClass());
    }

    public static function provideMinorUnitAmounts(): Iterator
    {
        yield 'two decimal places' => [1999, 'USD', 2, '19.99'];
        yield 'zero decimal places' => [1000, 'JPY', 0, '1000'];
        yield 'zero decimal places, larger amount' => [15000, 'KRW', 0, '15000'];
    }

    /**
     * @dataProvider provideMinorUnitAmounts
     */
    public function testShouldSendTheAmountInTheCurrencyDecimalPlaces(int $minorUnits, string $currencyCode, int $exp, string $expectedTotal): void
    {
        $gatewayMock = $this->createMock(GatewayInterface::class);
        $gatewayMock
            ->expects($this->any())
            ->method('execute')
            ->with($this->isInstanceOf(GetCurrency::class))
            ->willReturnCallback(function (GetCurrency $request) use ($currencyCode, $exp): void {
                $request->alpha3 = $currencyCode;
                $request->exp = $exp;
            })
        ;

        $captureToken = $this->createMock(TokenInterface::class);
        $captureToken->method('getTargetUrl')->willReturn('https://example.com/capture');

        $tokenFactoryMock = $this->createMock(GenericTokenFactoryInterface::class);
        $tokenFactoryMock->method('createCaptureToken')->willReturn($captureToken);

        $token = $this->createMock(TokenInterface::class);
        $token->method('getGatewayName')->willReturn('paypal_rest');
        $token->method('getAfterUrl')->willReturn('https://example.com/done');

        $action = new CaptureAction();
        $action->setGateway($gatewayMock);
        $action->setGenericTokenFactory($tokenFactoryMock);

        $request = new Capture($token);
        $request->setModel(new ArrayObject([
            'amount' => $minorUnits,
            'currency' => $currencyCode,
        ]));

        $method = new ReflectionMethod(CaptureAction::class, 'captureArrayAccess');

        /** @var PaypalPayment $payment */
        $payment = $method->invoke($action, $request->getModel(), $request);

        $amount = $payment->getTransactions()[0]->getAmount();
        $this->assertSame($expectedTotal, $amount->getTotal());
        $this->assertSame($currencyCode, $amount->getCurrency());
    }
}
