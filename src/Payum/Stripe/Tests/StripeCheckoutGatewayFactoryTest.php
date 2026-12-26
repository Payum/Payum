<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use Payum\Core\Exception\LogicException;
use Payum\Core\Tests\AbstractGatewayFactoryTest;
use Payum\Stripe\StripeCheckoutConfig;
use Payum\Stripe\StripeCheckoutGatewayFactory;
use Payum\Stripe\StripeDirectGatewayFactory;
use Payum\Stripe\StripeJsGatewayFactory;

final class StripeCheckoutGatewayFactoryTest extends AbstractGatewayFactoryTest
{
    public function testShouldAddDefaultConfigPassedInConstructorWhileCreatingGatewayConfig(): void
    {
        $factory = new StripeCheckoutGatewayFactory([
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
        $factory = new StripeCheckoutGatewayFactory();

        $config = $factory->createConfig();

        $this->assertArrayHasKey('payum.default_options', $config);
        $this->assertSame([
            'publishable_key' => '',
            'secret_key' => '',
        ], $config['payum.default_options']);
    }

    public function testShouldConfigContainFactoryNameAndTitle(): void
    {
        $factory = new StripeCheckoutGatewayFactory();

        $config = $factory->createConfig();

        $this->assertArrayHasKey('payum.factory_name', $config);
        $this->assertSame('stripe_checkout', $config['payum.factory_name']);

        $this->assertArrayHasKey('payum.factory_title', $config);
        $this->assertSame('Stripe Checkout', $config['payum.factory_title']);
    }

    public function testShouldThrowIfRequiredOptionsNotPassed(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The publishable_key, secret_key fields are required.');
        $factory = new StripeCheckoutGatewayFactory();

        $factory->create();
    }

    public function testShouldConfigurePaths(): void
    {
        $factory = new StripeCheckoutGatewayFactory();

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

    /**
     * @dataProvider provideFactories
     *
     * @param class-string<StripeCheckoutGatewayFactory> $factory
     */
    public function testShouldNameItsReplacementOnlyWhenItIsTheFactoryInUse(string $factory, int $expected): void
    {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            (new $factory())->createConfig();
        } finally {
            restore_error_handler();
        }

        $this->assertCount($expected, array_filter(
            $messages,
            static fn (string $message): bool => str_contains($message, StripeCheckoutConfig::class),
        ));
    }

    /**
     * @return iterable<string, array{class-string<StripeCheckoutGatewayFactory>, int}>
     */
    public static function provideFactories(): iterable
    {
        yield 'Checkout' => [StripeCheckoutGatewayFactory::class, 1];
        yield 'Stripe.js' => [StripeJsGatewayFactory::class, 0];
        yield 'Direct' => [StripeDirectGatewayFactory::class, 0];
    }

    protected function getGatewayFactoryClass(): string
    {
        return StripeCheckoutGatewayFactory::class;
    }

    protected function getRequiredOptions(): array
    {
        return [
            'publishable_key' => 'aPubKey',
            'secret_key' => 'aSecretKey',
        ];
    }
}
