<?php

declare(strict_types=1);

namespace Payum\Core\Tests;

use League\Uri\Uri;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Config\GatewayConfig;
use Payum\Core\Gateway\GatewayInterface;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Metadata\Logo;
use Payum\Core\Metadata\Logo\Url;
use Payum\Core\Model\Payment;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\NextAction\Challenge;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Storage\FilesystemStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use function sys_get_temp_dir;
use function uniqid;

/**
 * The customer is sent to a 3-D Secure page, comes back to the capture token's URL, and the same capture
 * finishes the payment.
 */
final class ChallengeRoundTripTest extends TestCase
{
    /**
     * @var Payum<object>
     */
    private Payum $payum;

    /**
     * @var array<string, mixed>
     */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $_SERVER = [
            'HTTP_HOST' => 'shop.example.com',
        ];
        ChallengingCaptureHandler::$parameters = [];
        $this->payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
            ->registerGateway('acme', new ChallengingConfig())
            ->getPayum();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    public function testShouldRedirectToAChallengeWithoutParametersAndFinishOnTheWayBack(): void
    {
        $token = $this->prepare();

        $response = $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('https://acs.test/3ds', $response->getTargetUrl());
        $this->assertSame(PaymentStatus::Pending, $this->paymentOf($token)->getStatus());

        // The PSP adds parameters of its own to the URL it was given.
        $response = $this->payum->capture(Request::create($token->getTargetUrl() . '&psp_reference=1'));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($token->getAfterUrl(), $response->getTargetUrl());
        $this->assertSame(PaymentStatus::Captured, $this->paymentOf($token)->getStatus());
    }

    public function testShouldPostTheParametersOfAChallenge(): void
    {
        ChallengingCaptureHandler::$parameters = [
            'creq' => 'a"b',
        ];

        $response = $this->payum->capture(Request::create($this->prepare()->getTargetUrl()));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('action="https://acs.test/3ds"', (string) $response->getContent());
        $this->assertStringContainsString('name="creq" value="a&quot;b"', (string) $response->getContent());
    }

    private function prepare(): TokenInterface
    {
        $payment = new Payment();
        $payment->setNumber(uniqid('challenge-', true));
        $payment->setTotalAmount(100);
        $payment->setCurrencyCode('EUR');

        return $this->payum->prepare('acme', $payment, 'done.php');
    }

    private function paymentOf(TokenInterface $token): Payment
    {
        $payment = $this->payum->getStorage(Payment::class)->find($token->getDetails());
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }
}

final class ChallengingConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return ChallengingGateway::class;
    }
}

final class ChallengingGateway implements GatewayInterface
{
    public function name(): string
    {
        return 'Acme';
    }

    public function logo(): Logo
    {
        return Url::create('https://acme.test/logo.svg');
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://acme.test');
    }

    public function configClass(): string
    {
        return ChallengingConfig::class;
    }

    public function handlers(): array
    {
        return [ChallengingCaptureHandler::class];
    }
}

final class ChallengingCaptureHandler implements CaptureHandlerInterface
{
    /**
     * @var array<string, string>
     */
    public static array $parameters = [];

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        $state = $context->state();

        if ($state['charge_id']) {
            return CaptureResult::captured($state['charge_id']);
        }

        $state['charge_id'] = 'ch_1';

        return CaptureResult::pending(new Challenge('https://acs.test/3ds', self::$parameters, '2.2.0'));
    }
}
