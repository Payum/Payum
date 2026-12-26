<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use ArrayObject;
use DateTime;
use Payum\Core\Action\ActionInterface;
use Payum\Core\Exception\LogicException;
use Payum\Core\Model\CreditCard;
use Payum\Core\PayumBuilder;
use Payum\Core\Request\Capture;
use Payum\Core\Request\ObtainCreditCard;
use Payum\Core\Tests\AbstractGatewayFactoryTest;
use Payum\Stripe\StripeDirectGatewayFactory;
use Payum\Stripe\Tests\Fixture\FakeStripe;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use function json_encode;

final class StripeDirectGatewayFactoryTest extends AbstractGatewayFactoryTest
{
    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }

    public function testShouldAddDefaultConfigPassedInConstructorWhileCreatingGatewayConfig(): void
    {
        $factory = new StripeDirectGatewayFactory([
            'foo' => 'fooVal',
            'bar' => 'barVal',
        ]);

        $config = $factory->createConfig();

        $this->assertArrayHasKey('foo', $config);
        $this->assertSame('fooVal', $config['foo']);

        $this->assertArrayHasKey('bar', $config);
        $this->assertSame('barVal', $config['bar']);
    }

    public function testShouldConfigContainDefaultOptions(): void
    {
        $factory = new StripeDirectGatewayFactory();

        $config = $factory->createConfig();

        $this->assertArrayHasKey('payum.default_options', $config);
        $this->assertSame([
            'publishable_key' => '',
            'secret_key' => '',
        ], $config['payum.default_options']);
    }

    public function testShouldConfigContainFactoryNameAndTitle(): void
    {
        $factory = new StripeDirectGatewayFactory();

        $config = $factory->createConfig();

        $this->assertArrayHasKey('payum.factory_name', $config);
        $this->assertSame('stripe_direct', $config['payum.factory_name']);

        $this->assertArrayHasKey('payum.factory_title', $config);
        $this->assertSame('Stripe Direct', $config['payum.factory_title']);
    }

    public function testShouldThrowIfRequiredOptionsNotPassed(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The publishable_key, secret_key fields are required.');
        $factory = new StripeDirectGatewayFactory();

        $factory->create();
    }

    public function testShouldConfigurePaths(): void
    {
        $factory = new StripeDirectGatewayFactory();

        $config = $factory->createConfig();

        $this->assertNotEmpty($config);

        $this->assertIsArray($config['payum.paths']);
        $this->assertNotEmpty($config['payum.paths']);

        $this->assertArrayHasKey('PayumCore', $config['payum.paths']);
        $this->assertStringEndsWith('Resources/views', $config['payum.paths']['PayumCore']);
        $this->assertFileExists($config['payum.paths']['PayumCore']);

        $this->assertArrayHasKey('PayumStripe', $config['payum.paths']);
        $this->assertStringEndsWith('Resources/views', $config['payum.paths']['PayumStripe']);
        $this->assertFileExists($config['payum.paths']['PayumStripe']);
    }

    public function testShouldChargeTheCardTheCustomerIsAskedFor(): void
    {
        $stripe = FakeStripe::install();
        $stripe->willAnswer([
            'id' => 'tok_1',
            'object' => 'token',
            'card' => [
                'last4' => '4242',
            ],
        ]);
        $stripe->willAnswer(FakeStripe::charge());

        $details = $this->capture();

        $this->assertSame('/v1/tokens', $stripe->sent[0]['path']);
        $this->assertSame([
            'card' => [
                'number' => '4242424242424242',
                'exp_month' => '12',
                'exp_year' => '2030',
                'cvc' => '987',
            ],
        ], $stripe->sent[0]['params']);
        $this->assertSame('tok_1', $stripe->sent[1]['params']['card']);
        $this->assertSame('ch_1', $details['id']);
        $this->assertStringNotContainsString('4242424242424242', (string) json_encode($details));
        $this->assertStringNotContainsString('987', (string) json_encode($details));
    }

    public function testShouldKeepNothingOfACardStripeRefuses(): void
    {
        FakeStripe::install()->willDecline('incorrect_number');

        $details = new ArrayObject([
            'amount' => 1234,
            'currency' => 'EUR',
        ]);

        try {
            $this->capture($details);
            $this->fail('There is no token to charge.');
        } catch (LogicException) {
        }

        $this->assertSame('failed', $details['status']);
        $this->assertStringNotContainsString('4242424242424242', (string) json_encode($details));
        $this->assertStringNotContainsString('987', (string) json_encode($details));
    }

    protected function getGatewayFactoryClass(): string
    {
        return StripeDirectGatewayFactory::class;
    }

    /**
     * @return array<string, string>
     */
    protected function getRequiredOptions(): array
    {
        return [
            'publishable_key' => 'aPubKey',
            'secret_key' => 'aSecretKey',
        ];
    }

    /**
     * @param ArrayObject<string, mixed>|null $details
     *
     * @return ArrayObject<string, mixed>
     */
    private function capture(?ArrayObject $details = null): ArrayObject
    {
        $details ??= new ArrayObject([
            'amount' => 1234,
            'currency' => 'EUR',
        ]);

        (new PayumBuilder())
            ->addGateway('stripe', $this->getRequiredOptions() + [
                'factory' => 'stripe_direct',
                'payum.action.obtain_credit_card' => new GivesACardAction(),
            ])
            ->getPayum()
            ->getGateway('stripe')
            ->execute(new Capture($details));

        return $details;
    }
}

final class GivesACardAction implements ActionInterface
{
    public function execute($request): void
    {
        $card = new CreditCard();
        $card->setNumber('4242424242424242');
        $card->setSecurityCode('987');
        $card->setExpireAt(new DateTime('2030-12-31'));

        $request->set($card);
    }

    public function supports($request): bool
    {
        return $request instanceof ObtainCreditCard;
    }
}
