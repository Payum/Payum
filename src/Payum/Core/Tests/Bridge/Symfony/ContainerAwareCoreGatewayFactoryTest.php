<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Bridge\Symfony;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Bridge\Symfony\ContainerAwareCoreGatewayFactory;
use Payum\Core\CoreGatewayFactory;
use Payum\Core\GatewayFactory;
use Payum\Core\GatewayInterface;
use Payum\Core\Model\GatewayConfig;
use Payum\Core\Registry\DynamicRegistry;
use Payum\Core\Registry\SimpleRegistry;
use Payum\Core\Storage\StorageInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Symfony\Component\DependencyInjection\Container;

final class ContainerAwareCoreGatewayFactoryTest extends TestCase
{
    public function testShouldExtendCoreGatewayFactory(): void
    {
        $rc = new ReflectionClass(ContainerAwareCoreGatewayFactory::class);

        $this->assertTrue($rc->isSubclassOf(CoreGatewayFactory::class));
    }

    /**
     * NOTE: The "@group legacy" annotation is only added since we have some deprecated config options.
     * The annotation can be removed once the deprecated configs has been removed in 3.0
     *
     * @group legacy
     */
    public function testShouldResolveContainerParameter(): void
    {
        $container = new Container();
        $container->setParameter('foo', 'fooVal');
        $container->setParameter('bar.baz_ololo', 'barBazOloloVal');

        $factory = new ContainerAwareCoreGatewayFactory();
        $factory->setContainer($container);

        $called = false;

        $factory->create([
            'foo' => '%foo%',
            'bar' => '%bar.baz_ololo%',
            'test' => function (ArrayObject $config) use (&$called): void {
                $called = true;

                $this->assertSame('fooVal', $config['foo']);
                $this->assertSame('barBazOloloVal', $config['bar']);
            },
        ]);

        $this->assertTrue($called);
    }

    /**
     * NOTE: The "@group legacy" annotation is only added since we have some deprecated config options.
     * The annotation can be removed once the deprecated configs has been removed in 3.0
     *
     * @group legacy
     */
    public function testShouldResolveTemplateFromContainerParameter(): void
    {
        $container = new Container();
        $container->setParameter('a_template_parameter', '@aTemplate');

        $factory = new ContainerAwareCoreGatewayFactory();
        $factory->setContainer($container);

        $called = false;

        $factory->create([
            'payum.template.foo' => '%a_template_parameter%',
            'test' => function (ArrayObject $config) use (&$called): void {
                $called = true;

                $this->assertSame('@aTemplate', $config['payum.template.foo']);
            },
        ]);

        $this->assertTrue($called);
    }

    public function testShouldSkipContainerServiceIfSuchNotExist(): void
    {
        $container = new Container();

        $factory = new ContainerAwareCoreGatewayFactory();
        $factory->setContainer($container);

        $called = false;

        $factory->create([
            'foo' => '@anActionService',
            'test' => function (ArrayObject $config) use (&$called): void {
                $called = true;

                $this->assertSame('@anActionService', $config['foo']);
            },
        ]);

        $this->assertTrue($called);
    }

    public function testShouldResolveContainerServiceIfSuchExist(): void
    {
        $service = new stdClass();

        $container = new Container();
        $container->set('anActionService', $service);

        $factory = new ContainerAwareCoreGatewayFactory();
        $factory->setContainer($container);

        $called = false;

        $factory->create([
            'foo' => '@anActionService',
            'test' => function (ArrayObject $config) use (&$called, $service): void {
                $called = true;

                $this->assertSame($service, $config['foo']);
            },
        ]);

        $this->assertTrue($called);
    }

    public function testShouldSkipEmptyStringValue(): void
    {
        $factory = new ContainerAwareCoreGatewayFactory();
        $factory->setContainer(new Container());

        $this->assertInstanceOf(GatewayInterface::class, $factory->create([
            'foo' => '',
        ]));
    }

    /**
     * @group legacy
     *
     * @dataProvider provideReferences
     */
    public function testShouldKeepOptionsOfAStoredGatewayConfigLiteral(string $value): void
    {
        $container = new Container();
        $container->setParameter('a_parameter', 'aValue');
        $container->setParameter('app_parameter', 'appValue');
        $container->set('a_service', new stdClass());

        $coreFactory = new ContainerAwareCoreGatewayFactory();
        $coreFactory->setContainer($container);

        $actual = null;
        $factory = new GatewayFactory([
            'from_app' => '%app_parameter%',
            'test' => static function (ArrayObject $config) use (&$actual): void {
                $actual = [$config['an_option'], $config['from_app']];
            },
        ], $coreFactory);

        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setGatewayName('stored');
        $gatewayConfig->setConfig([
            'factory' => 'a_factory',
            'an_option' => $value,
            DynamicRegistry::STORED_OPTIONS => [],
        ]);

        $storage = $this->createMock(StorageInterface::class);
        $storage->method('findBy')->willReturn([$gatewayConfig]);

        (new DynamicRegistry($storage, new SimpleRegistry([], [], [
            'a_factory' => $factory,
        ])))->getGateway('stored');

        $this->assertSame([$value, 'appValue'], $actual);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideReferences(): iterable
    {
        yield 'parameter' => ['%a_parameter%'];
        yield 'service' => ['@a_service'];
        yield 'static method' => [self::class . '::provideReferences'];
    }
}
