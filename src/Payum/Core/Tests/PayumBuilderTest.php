<?php

declare(strict_types=1);

namespace Payum\Core\Tests;

use DI\ContainerBuilder;
use League\Uri\Uri;
use LogicException;
use Omnipay\Dummy\Gateway as OmnipayGateway;
use Payum\AuthorizeNet\Aim\AuthorizeNetAimGatewayFactory;
use Payum\Be2Bill\Be2BillDirectGatewayFactory;
use Payum\Be2Bill\Be2BillOffsiteGatewayFactory;
use Payum\Core\Action\ActionInterface;
use Payum\Core\Bridge\PlainPhp\Security\HttpRequestVerifier;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Config\GatewayConfig;
use Payum\Core\CoreGatewayFactory;
use Payum\Core\DI\ContainerConfiguration;
use Payum\Core\Exception\InvalidArgumentException;
use Payum\Core\Exception\LogicException as PayumLogicException;
use Payum\Core\Extension\StorageExtension;
use Payum\Core\Gateway;
use Payum\Core\Gateway\DeclaresTemplates;
use Payum\Core\Gateway\GatewayInterface as PaymentGateway;
use Payum\Core\GatewayFactory;
use Payum\Core\GatewayFactoryInterface;
use Payum\Core\Handler\CaptureHandlerInterface;
use Payum\Core\Handler\Context;
use Payum\Core\Metadata\Logo;
use Payum\Core\Metadata\Logo\Url;
use Payum\Core\Model\ArrayObject;
use Payum\Core\Model\Customer;
use Payum\Core\Model\Payment;
use Payum\Core\Model\Payout;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Model\Subscription;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Registry\RegistryInterface;
use Payum\Core\Registry\SimpleRegistry;
use Payum\Core\Registry\StorageRegistryInterface;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Security\GenericTokenFactory;
use Payum\Core\Security\GenericTokenFactoryInterface;
use Payum\Core\Security\HttpRequestVerifierInterface;
use Payum\Core\Security\TokenFactoryInterface;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Storage\StorageInterface;
use Payum\Core\Template\RendererInterface;
use Payum\Klarna\Checkout\KlarnaCheckoutGatewayFactory;
use Payum\Klarna\Invoice\KlarnaInvoiceGatewayFactory;
use Payum\Offline\OfflineGatewayFactory;
use Payum\OmnipayV3Bridge\OmnipayGatewayFactory;
use Payum\Payex\PayexGatewayFactory;
use Payum\Paypal\ExpressCheckout\Nvp\PaypalExpressCheckoutGatewayFactory;
use Payum\Paypal\Masspay\Nvp\PaypalMasspayGatewayFactory;
use Payum\Paypal\ProCheckout\Nvp\PaypalProCheckoutGatewayFactory;
use Payum\Paypal\Rest\PaypalRestGatewayFactory;
use Payum\Stripe\StripeCheckoutGatewayFactory;
use Payum\Stripe\StripeJsGatewayFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use function DI\autowire;

final class PayumBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER = [
            'HTTP_HOST' => 'payum.dev',
        ];
    }

    public function testCreatingNotifyTokenForUnsavedPayoutThrowsLogicException(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGateway('offline', [
                'factory' => 'offline',
            ])
            ->getPayum();
        $payout = new Payout();
        $payout->setTotalAmount(100);
        $payout->setCurrencyCode('EUR');

        $this->expectException(PayumLogicException::class);
        $this->expectExceptionMessage('The model must be persisted before usage of this method');

        $payum->getTokenFactory()->createNotifyToken('offline', $payout);
    }

    public function testShouldKeepTheApplicationsStoragesWhenNoTokenStorageIsSet(): void
    {
        $payments = $this->createMock(StorageInterface::class);
        $payouts = $this->createMock(StorageInterface::class);

        $payum = (new PayumBuilder())
            ->addStorage(Payment::class, $payments)
            ->addStorage(Payout::class, $payouts)
            ->getPayum()
        ;

        $this->assertSame($payments, $payum->getStorage(Payment::class));
        $this->assertSame($payouts, $payum->getStorage(Payout::class));
        $this->assertArrayHasKey(ArrayObject::class, $payum->getStorages());
    }

    public function testShouldNotReplaceStoragesAddedBeforeTheDefaults(): void
    {
        $payments = $this->createMock(StorageInterface::class);
        $tokens = $this->createMock(StorageInterface::class);

        $payum = (new PayumBuilder())
            ->addStorage(Payment::class, $payments)
            ->setTokenStorage($tokens)
            ->addDefaultStorages()
            ->getPayum()
        ;

        $this->assertSame($payments, $payum->getStorage(Payment::class));
        $this->assertSame($tokens, $payum->getTokenStorage());
    }

    public function testShouldBuildDefaultPayum(): void
    {
        $payum = (new PayumBuilder())->getPayum();

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertInstanceOf(HttpRequestVerifier::class, $payum->getHttpRequestVerifier());
        $this->assertInstanceOf(GenericTokenFactory::class, $payum->getTokenFactory());

        $this->assertIsArray($payum->getGateways());
        $this->assertCount(0, $payum->getGateways());

        $this->assertCount(6, $payum->getStorages());
        $this->assertArrayHasKey(Payment::class, $payum->getStorages());
        $this->assertArrayHasKey(ArrayObject::class, $payum->getStorages());
        $this->assertArrayHasKey(Payout::class, $payum->getStorages());
        $this->assertArrayHasKey(Customer::class, $payum->getStorages());
        $this->assertArrayHasKey(StoredPaymentMethod::class, $payum->getStorages());
        $this->assertArrayHasKey(Subscription::class, $payum->getStorages());

        $factories = $payum->getGatewayFactories();
        $this->assertIsArray($factories);
        $this->assertGreaterThan(40, $factories);

        $this->assertArrayHasKey('paypal_express_checkout', $factories);
        $this->assertInstanceOf(PaypalExpressCheckoutGatewayFactory::class, $factories['paypal_express_checkout']);

        $this->assertArrayHasKey('paypal_masspay', $factories);
        $this->assertInstanceOf(PaypalMasspayGatewayFactory::class, $factories['paypal_masspay']);

        $this->assertArrayHasKey('paypal_pro_checkout', $factories);
        $this->assertInstanceOf(PaypalProCheckoutGatewayFactory::class, $factories['paypal_pro_checkout']);

        $this->assertArrayHasKey('paypal_rest', $factories);
        $this->assertInstanceOf(PaypalRestGatewayFactory::class, $factories['paypal_rest']);

        $this->assertArrayHasKey('authorize_net_aim', $factories);
        $this->assertInstanceOf(AuthorizeNetAimGatewayFactory::class, $factories['authorize_net_aim']);

        $this->assertArrayHasKey('be2bill_direct', $factories);
        $this->assertInstanceOf(Be2BillDirectGatewayFactory::class, $factories['be2bill_direct']);

        $this->assertArrayHasKey('be2bill_offsite', $factories);
        $this->assertInstanceOf(Be2BillOffsiteGatewayFactory::class, $factories['be2bill_offsite']);

        $this->assertArrayHasKey('klarna_checkout', $factories);
        $this->assertInstanceOf(KlarnaCheckoutGatewayFactory::class, $factories['klarna_checkout']);

        $this->assertArrayHasKey('klarna_invoice', $factories);
        $this->assertInstanceOf(KlarnaInvoiceGatewayFactory::class, $factories['klarna_invoice']);

        $this->assertArrayHasKey('offline', $factories);
        $this->assertInstanceOf(OfflineGatewayFactory::class, $factories['offline']);

        $this->assertArrayHasKey('payex', $factories);
        $this->assertInstanceOf(PayexGatewayFactory::class, $factories['payex']);

        $this->assertArrayHasKey('stripe_checkout', $factories);
        $this->assertInstanceOf(StripeCheckoutGatewayFactory::class, $factories['stripe_checkout']);

        $this->assertArrayHasKey('stripe_js', $factories);
        $this->assertInstanceOf(StripeJsGatewayFactory::class, $factories['stripe_js']);
    }

    public function testShouldUseCustomHttpRequestVerifier(): void
    {
        /** @var HttpRequestVerifierInterface $expectedVerifier */
        $expectedVerifier = $this->createMock(HttpRequestVerifierInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setHttpRequestVerifier($expectedVerifier)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedVerifier, $payum->getHttpRequestVerifier());
    }

    public function testShouldUseHttpRequestVerifierBuilder(): void
    {
        /** @var HttpRequestVerifierInterface $expectedVerifier */
        $expectedVerifier = $this->createMock(HttpRequestVerifierInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setHttpRequestVerifier(function ($tokenStorage) use ($expectedVerifier) {
                $this->assertInstanceOf(StorageInterface::class, $tokenStorage);

                return $expectedVerifier;
            })
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedVerifier, $payum->getHttpRequestVerifier());
    }

    public function testThrowsIfHttpRequestVerifierBuilderReturnsInvalidInstance(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Builder returned invalid instance');
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setHttpRequestVerifier(fn () => new stdClass())
            ->getPayum()
        ;
    }

    public function testShouldUseCustomGenericTokenFactory(): void
    {
        /** @var GenericTokenFactoryInterface $expectedTokenFactory */
        $expectedTokenFactory = $this->createMock(GenericTokenFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGenericTokenFactory($expectedTokenFactory)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedTokenFactory, $payum->getTokenFactory());
    }

    public function testShouldUseGenericTokenFactoryBuilder(): void
    {
        /** @var GenericTokenFactoryInterface $expectedTokenFactory */
        $expectedTokenFactory = $this->createMock(GenericTokenFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGenericTokenFactory(function ($tokenFactory, $paths) use ($expectedTokenFactory) {
                $this->assertInstanceOf(TokenFactoryInterface::class, $tokenFactory);

                $this->assertIsArray($paths);
                $this->assertSame([
                    'capture' => 'capture.php',
                    'notify' => 'notify.php',
                    'authorize' => 'authorize.php',
                    'refund' => 'refund.php',
                    'payout' => 'payout.php',
                    'save_payment_method' => 'save-payment-method.php',
                    'create_subscription' => 'subscribe.php',
                    'done' => 'done.php',
                ], $paths);

                return $expectedTokenFactory;
            })
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedTokenFactory, $payum->getTokenFactory());
    }

    public function testShouldUseCustomGenericTokenFactoryPaths(): void
    {
        $expectedPaths = [
            'capture' => 'capture_custom.php',
            'notify' => 'notify_custom.php',
            'authorize' => 'authorize_custom.php',
            'refund' => 'refund_custom.php',
            'payout' => 'payout_custom.php',
            'save_payment_method' => 'save_payment_method_custom.php',
            'create_subscription' => 'subscribe_custom.php',
            'done' => 'done_custom.php',
        ];

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGenericTokenFactoryPaths($expectedPaths)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);

        $genericTokenFactory = $payum->getTokenFactory();
        $ref = new ReflectionProperty($genericTokenFactory, 'paths');

        $this->assertSame($expectedPaths, $ref->getValue($genericTokenFactory));
    }

    public function testShouldUseDonePhpAsThePrepareAfterPathByDefault(): void
    {
        $payum = $this->buildPayumCapturingThePrepareAfterPath('done.php');

        $payum->prepare('aGateway', new Payment(), 'done.php');
    }

    public function testShouldUseCustomDonePathFromGenericTokenFactoryPathsForPrepare(): void
    {
        $payum = $this->buildPayumCapturingThePrepareAfterPath('complete.php', [
            'done' => 'complete.php',
        ]);

        $payum->prepare('aGateway', new Payment(), 'complete.php');
    }

    public function testShouldNotAddTheDonePathToTheGenericTokenFactoryPaths(): void
    {
        $seenPaths = null;

        (new PayumBuilder())
            ->addDefaultStorages()
            ->setGenericTokenFactoryPaths([
                'done' => 'complete.php',
            ])
            ->setGenericTokenFactory(function ($tokenFactory, $paths) use (&$seenPaths) {
                $seenPaths = $paths;

                return $this->createGenericTokenFactoryMock();
            })
            ->getPayum()
        ;

        $this->assertIsArray($seenPaths);
        $this->assertSame('capture.php', $seenPaths['capture']);
    }

    public function testThrowsIfGenericTokenFactoryBuilderReturnInvalidInstance(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Builder returned invalid instance');
        (new PayumBuilder())
            ->addDefaultStorages()
            ->setGenericTokenFactory(fn () => new stdClass())
            ->getPayum()
        ;
    }

    public function testShouldUseCustomTokenFactory(): void
    {
        /** @var TokenFactoryInterface $expectedTokenFactory */
        $expectedTokenFactory = $this->createMock(TokenFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setTokenFactory($expectedTokenFactory)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);

        $genericTokenFactory = $payum->getTokenFactory();
        $ref = new ReflectionProperty($genericTokenFactory, 'tokenFactory');

        $this->assertSame($expectedTokenFactory, $ref->getValue($genericTokenFactory));
    }

    public function testShouldUseTokenFactoryBuilder(): void
    {
        /** @var TokenFactoryInterface $expectedTokenFactory */
        $expectedTokenFactory = $this->createMock(TokenFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setTokenFactory(function ($tokenStorage, $storageRegistry) use ($expectedTokenFactory) {
                $this->assertInstanceOf(StorageInterface::class, $tokenStorage);
                $this->assertInstanceOf(StorageRegistryInterface::class, $storageRegistry);

                return $expectedTokenFactory;
            })
            ->getPayum()
        ;

        $genericTokenFactory = $payum->getTokenFactory();
        $ref = new ReflectionProperty($genericTokenFactory, 'tokenFactory');

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedTokenFactory, $ref->getValue($genericTokenFactory));
    }

    public function testThrowsIfTokenFactoryBuilderReturnInvalidInstance(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Builder returned invalid instance');
        (new PayumBuilder())
            ->addDefaultStorages()
            ->setTokenFactory(fn () => new stdClass())
            ->getPayum()
        ;
    }

    public function testShouldAllowGetGatewayAddedAsInstance(): void
    {
        $expectedGateway = new Gateway();

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGateway('a_gateway', $expectedGateway)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedGateway, $payum->getGateway('a_gateway'));
    }

    public function testShouldAllowGetGatewayAddedAsConfig(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGateway('a_gateway', [
                'factory' => 'offline',
            ])
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertInstanceOf(Gateway::class, $payum->getGateway('a_gateway'));
    }

    public function testThrowIfTryToAddGatewayConfigWithoutFactoryKeySet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Gateway config must have factory set in it and it must not be empty.');
        (new PayumBuilder())
            ->addDefaultStorages()
            ->addGateway('a_gateway', [])
            ->getPayum()
        ;
    }

    public function testShouldAllowGetStorageAddedAsInstance(): void
    {
        /** @var StorageInterface<object> $expectedStorage */
        $expectedStorage = $this->createMock(StorageInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addStorage($expectedStorage::class, $expectedStorage)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedStorage, $payum->getStorage($expectedStorage::class));
    }

    public function testShouldAllowGetGatewayFactoryAddedAsInstance(): void
    {
        /** @var GatewayFactoryInterface $expectedFactory */
        $expectedFactory = $this->createMock(GatewayFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGatewayFactory('a_factory', $expectedFactory)
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedFactory, $payum->getGatewayFactory('a_factory'));
    }

    public function testShouldAllowGetGatewayFactoryAddedAsCallbackFactory(): void
    {
        $expectedFactory = null;

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGatewayFactory('a_factory', function (array $config, GatewayFactoryInterface $coreGatewayFactory) use (&$expectedFactory) {
                $expectedFactory = new GatewayFactory($config, $coreGatewayFactory);

                return $expectedFactory;
            })
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($expectedFactory, $payum->getGatewayFactory('a_factory'));
    }

    public function testShouldPassAddedConfigToGatewayCallbackFactory(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGatewayFactoryConfig('a_factory', [
                'foo' => 'fooVal',
            ])
            ->addGatewayFactory('a_factory', function (array $config, GatewayFactoryInterface $coreGatewayFactory) use (&$expectedFactory) {
                $this->assertSame([
                    'foo' => 'fooVal',
                ], $config);

                return new GatewayFactory($config, $coreGatewayFactory);
            })
            ->getPayum()
        ;
    }

    public function testShouldReuseAddedFactoriesForGatewayCreatedFromConfig(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGatewayFactory('a_factory', new OfflineGatewayFactory())
            ->addGateway('a_gateway', [
                'factory' => 'a_factory',
            ])
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertInstanceOf(Gateway::class, $payum->getGateway('a_gateway'));
    }

    public function testShouldReuseGatewaysFromMainRegistryAndFallbackOne(): void
    {
        $fallbackGateway = new Gateway();
        $mainGateway = new Gateway();

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGateway('fallback_factory', $fallbackGateway)
            ->setMainRegistry(new SimpleRegistry([
                'main_gateway' => $mainGateway,
            ]))
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($mainGateway, $payum->getGateway('main_gateway'));
        $this->assertSame($fallbackGateway, $payum->getGateway('fallback_factory'));
    }

    public function testShouldAllowSetReuseGatewaysFromMainRegistryAndFallbackOne(): void
    {
        $fallbackGateway = new Gateway();
        $mainGateway = new Gateway();

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGateway('fallback_factory', $fallbackGateway)
            ->setMainRegistry(new SimpleRegistry([
                'main_gateway' => $mainGateway,
            ]))
            ->getPayum()
        ;

        $this->assertInstanceOf(Payum::class, $payum);
        $this->assertSame($mainGateway, $payum->getGateway('main_gateway'));
        $this->assertSame($fallbackGateway, $payum->getGateway('fallback_factory'));
    }

    public function testShouldUseCustomCoreGatewayFactory(): void
    {
        $expectedCoreGatewayFactory = $this->createMock(GatewayFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setCoreGatewayFactory($expectedCoreGatewayFactory)
            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('offline');

        $this->assertInstanceOf(OfflineGatewayFactory::class, $gatewayFactory);

        $ref = new ReflectionProperty($gatewayFactory, 'coreGatewayFactory');

        $this->assertSame($expectedCoreGatewayFactory, $ref->getValue($gatewayFactory));
    }

    public function testShouldUseCoreGatewayFactoryBuilder(): void
    {
        $expectedCoreGatewayFactory = $this->createMock(GatewayFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setCoreGatewayFactory(function ($config) use ($expectedCoreGatewayFactory) {
                $this->assertIsArray($config);
                $this->assertNotEmpty($config);

                return $expectedCoreGatewayFactory;
            })
            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('offline');

        $this->assertInstanceOf(OfflineGatewayFactory::class, $gatewayFactory);

        $ref = new ReflectionProperty($gatewayFactory, 'coreGatewayFactory');

        $this->assertSame($expectedCoreGatewayFactory, $ref->getValue($gatewayFactory));
    }

    public function testShouldAddStorageExtensionForTheAddedStorage(): void
    {
        /** @var StorageInterface<object> $expectedStorage */
        $expectedStorage = $this->createMock(StorageInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addStorage(TestModel::class, $expectedStorage)
            ->setCoreGatewayFactory(function ($config) use ($expectedStorage) {
                $this->assertIsArray($config);
                $this->assertArrayHasKey('payum.extension.storage_payum_core_tests_testmodel', $config, var_export($config, true));
                $this->assertInstanceOf(StorageExtension::class, $config['payum.extension.storage_payum_core_tests_testmodel']);

                $ref = new ReflectionProperty($config['payum.extension.storage_payum_core_tests_testmodel'], 'storage');

                $this->assertSame($expectedStorage, $ref->getValue($config['payum.extension.storage_payum_core_tests_testmodel']));

                return new CoreGatewayFactory($config);
            })
            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('offline');

        $this->assertInstanceOf(OfflineGatewayFactory::class, $gatewayFactory);

        $config = $gatewayFactory->createConfig([]);

        $this->assertArrayHasKey('payum.extension.storage_payum_core_tests_testmodel', $config, var_export($config, true));
        $this->assertInstanceOf(StorageExtension::class, $config['payum.extension.storage_payum_core_tests_testmodel']);

        $ref = new ReflectionProperty($config['payum.extension.storage_payum_core_tests_testmodel'], 'storage');

        $this->assertSame($expectedStorage, $ref->getValue($config['payum.extension.storage_payum_core_tests_testmodel']));
    }

    public function testShouldAllowAddGatewayFactorySpecificConfig(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGatewayFactoryConfig('offline', [
                'foo' => 'fooVal',
            ])

            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('offline');

        $this->assertInstanceOf(OfflineGatewayFactory::class, $gatewayFactory);

        $config = $gatewayFactory->createConfig([]);

        $this->assertArrayHasKey('foo', $config, var_export($config, true));
        $this->assertSame('fooVal', $config['foo']);
    }

    public function testThrowsIfCoreGatewayFactoryBuilderReturnInvalidInstance(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Builder returned invalid instance');
        $expectedCoreGateway = $this->createMock(GatewayFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setCoreGatewayFactory(fn () => new stdClass())
            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('offline');

        $this->assertInstanceOf(OfflineGatewayFactory::class, $gatewayFactory);

        $ref = new ReflectionProperty($gatewayFactory, 'coreGatewayFactory');

        $this->assertSame($expectedCoreGateway, $ref->getValue($gatewayFactory));
    }

    public function testShouldRegisterOmnipayV3Factories(): void
    {
        if (! class_exists(OmnipayGateway::class)) {
            $this->markTestSkipped('Either omnipay or\and omnipay bridge are not installed. Skip');
        }

        $expectedCoreGatewayFactory = $this->createMock(GatewayFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setCoreGatewayFactory($expectedCoreGatewayFactory)
            ->getPayum()
        ;

        $gatewayFactories = $payum->getGatewayFactories();

        $this->assertArrayHasKey('omnipay', $gatewayFactories);
    }

    public function testShouldInjectCoreGatewayFactoryToOmnipayV3Factory(): void
    {
        if (! class_exists(OmnipayGateway::class)) {
            $this->markTestSkipped('Either omnipay or\and omnipay bridge are not installed. Skip');
        }

        $expectedCoreGatewayFactory = $this->createMock(GatewayFactoryInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setCoreGatewayFactory($expectedCoreGatewayFactory)
            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('omnipay');

        $this->assertInstanceOf(OmnipayGatewayFactory::class, $gatewayFactory);

        $ref = new ReflectionProperty($gatewayFactory, 'coreGatewayFactory');

        $this->assertSame($expectedCoreGatewayFactory, $ref->getValue($gatewayFactory));
    }

    public function testShouldInjectExpectedOmnipayV3GatewayInstanceAsApi(): void
    {
        if (! class_exists(OmnipayGateway::class)) {
            $this->markTestSkipped('Either omnipay or\and omnipay bridge are not installed. Skip');
        }

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->getPayum()
        ;

        $gatewayFactory = $payum->getGatewayFactory('omnipay');

        $this->assertInstanceOf(OmnipayGatewayFactory::class, $gatewayFactory);

        $gateway = $gatewayFactory->create([
            'type' => 'dummy',
        ]);

        $ref = new ReflectionProperty($gateway, 'apis');
        $apis = $ref->getValue($gateway);

        $this->assertCount(2, $apis);
        $this->assertInstanceOf(OmnipayGateway::class, $apis[1]);
        $this->assertSame('Dummy', $apis[1]->getName());
    }

    public function testShouldAddTokenStorageToCoreGatewayConfig(): void
    {
        $tokenStorageMock = $this->createMock(StorageInterface::class);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setTokenStorage($tokenStorageMock)
            ->setCoreGatewayFactory(function ($config) use ($tokenStorageMock) {
                $this->assertIsArray($config);
                $this->assertArrayHasKey('payum.security.token_storage', $config);
                $this->assertSame($tokenStorageMock, $config['payum.security.token_storage']);

                return new CoreGatewayFactory();
            })
            ->getPayum()
        ;
    }

    public function testShouldAllowAddCoreGatewayConfig(): void
    {
        $payumBuilder = new PayumBuilder();

        $payumBuilder->setCoreGatewayFactoryConfig([
            'foo' => 'fooVal',
            'bar' => 'barVal',
        ]);
        $ref = new ReflectionProperty($payumBuilder, 'coreGatewayFactoryConfig');

        $this->assertSame([
            'foo' => 'fooVal',
            'bar' => 'barVal',
        ], $ref->getValue($payumBuilder));

        $payumBuilder->addCoreGatewayFactoryConfig([
            'baz' => 'bazVal',
            'foo' => 'fooNewVal',
        ]);

        $this->assertSame([
            'foo' => 'fooNewVal',
            'bar' => 'barVal',
            'baz' => 'bazVal',
        ], $ref->getValue($payumBuilder));
    }

    public function testShouldAllowAddGatewayConfigSeveralTimes(): void
    {
        $payumBuilder = new PayumBuilder();

        $payumBuilder->addGateway('foo', [
            'factory' => 'aFactory',
            'foo' => 'fooVal',
            'bar' => 'barVal',
        ]);
        $ref = new ReflectionProperty($payumBuilder, 'gatewayConfigs');

        $this->assertSame([
            'foo' => [
                'factory' => 'aFactory',
                'foo' => 'fooVal',
                'bar' => 'barVal',

            ],
        ], $ref->getValue($payumBuilder));

        $payumBuilder->addGateway('foo', [
            'baz' => 'bazVal',
            'foo' => 'fooNewVal',
        ]);

        $this->assertSame([
            'foo' => [
                'factory' => 'aFactory',
                'foo' => 'fooNewVal',
                'bar' => 'barVal',
                'baz' => 'bazVal',

            ],
        ], $ref->getValue($payumBuilder));
    }

    public function testShouldAllowAddGatewayFactoryConfigSeveralTimes(): void
    {
        $payumBuilder = new PayumBuilder();

        $payumBuilder->addGatewayFactoryConfig('foo', [
            'foo' => 'fooVal',
            'bar' => 'barVal',
        ]);
        $ref = new ReflectionProperty($payumBuilder, 'gatewayFactoryConfigs');

        $this->assertSame([
            'foo' => [
                'foo' => 'fooVal',
                'bar' => 'barVal',

            ],
        ], $ref->getValue($payumBuilder));

        $payumBuilder->addGatewayFactoryConfig('foo', [
            'baz' => 'bazVal',
            'foo' => 'fooNewVal',
        ]);

        $this->assertSame([
            'foo' => [
                'foo' => 'fooNewVal',
                'bar' => 'barVal',
                'baz' => 'bazVal',

            ],
        ], $ref->getValue($payumBuilder));
    }

    public function testShouldAllowBuildGatewayWithCoreGatewayFactory(): void
    {
        $payumBuilder = new PayumBuilder();

        $payum = $payumBuilder
            ->addDefaultStorages()
            ->addGateway('foo', [
                'factory' => 'core',
            ])

            ->getPayum()
        ;

        $gateway = $payum->getGateway('foo');

        $this->assertInstanceOf(Gateway::class, $gateway);
    }

    public function testShouldLetTheApplicationRenderIntoTheFragmentLayout(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderTemplateConfig())
            ->setLayout('@PayumCore/fragment.html.twig')
            ->getPayum();

        $output = $payum->renderer()->render('@PayumBuilderAcme/builder_checkout.html.twig', [
            'amount' => 123,
        ]);

        $this->assertStringNotContainsString('<!DOCTYPE html>', $output);
        $this->assertStringContainsString('Pay 123', $output);
    }

    public function testShouldThrowWhenAGatewayDeclaresItsOwnRenderer(): void
    {
        $builder = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderRendererDeclaringConfig());

        try {
            $builder->getPayum();

            $this->fail('Expected a LogicException.');
        } catch (PayumLogicException $e) {
            $this->assertStringContainsString(BuilderRendererDeclaringGateway::class, $e->getMessage());
            $this->assertStringContainsString(RendererInterface::class, $e->getMessage());
        }
    }

    public function testShouldReportAnActionFromTheCoreConfigThatAGatewayBuiltFromHandlersIgnores(): void
    {
        $builder = (new PayumBuilder())
            ->addDefaultStorages()
            ->addCoreGatewayFactoryConfig([
                'payum.action.convert_payment' => new BuilderAppConvertAction(),
            ])
            ->registerGateway('acme', new BuilderTemplateConfig());

        $this->assertSame([
            'Since payum/core 2.0.0: Gateway "acme" is built from handlers and ignores payum.action.convert_payment. A payum.action.* entry only reaches a 1.x gateway, and is removed in 3.0. Write what a Convert action added onto the payment\'s details before executing the command, or decorate the gateway\'s handler in configureContainer().',
        ], $this->actionDeprecations(static fn () => $builder->getPayum()));
    }

    public function testShouldReportAnActionFromAGlobalServiceThatAGatewayBuiltFromHandlersIgnores(): void
    {
        $builder = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGlobalService('payum.action.convert_payment', new BuilderAppConvertAction())
            ->addGlobalService('payum.action.status', new BuilderAppConvertAction())
            ->registerGateway('acme', new BuilderTemplateConfig());

        $deprecations = $this->actionDeprecations(static fn () => $builder->getPayum());

        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('ignores payum.action.convert_payment, payum.action.status.', $deprecations[0]);
    }

    public function testShouldNotReportActionsWhenTheApplicationRegistersNone(): void
    {
        $builder = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderTemplateConfig());

        $this->assertSame([], $this->actionDeprecations(static fn () => $builder->getPayum()));
    }

    public function testShouldUseAHandlerDecoratorTheGatewayBindsToTheInterface(): void
    {
        $result = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderDecoratedHandlerConfig())
            ->getPayum()
            ->getGateway('acme')
            ->execute(CaptureCommand::forPayment($this->buildPayment()))
        ;

        $this->assertSame('decorated:txn_1', $result->transactionId);
    }

    public function testShouldUseAHandlerTheGatewayBuildsItself(): void
    {
        $result = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderSelfBuiltHandlerConfig())
            ->getPayum()
            ->getGateway('acme')
            ->execute(CaptureCommand::forPayment($this->buildPayment()))
        ;

        // The handler takes a string, which nothing could autowire.
        $this->assertSame('txn_from_config', $result->transactionId);
    }

    public function testShouldBuildAndRunACommandWithoutAHttpHost(): void
    {
        $_SERVER = [];

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderSelfBuiltHandlerConfig())
            ->getPayum()
        ;

        $this->assertInstanceOf(GenericTokenFactory::class, $payum->getTokenFactory());

        $result = $payum->getGateway('acme')->execute(CaptureCommand::forPayment($this->buildPayment()));

        $this->assertSame('txn_from_config', $result->transactionId);
    }

    public function testShouldRegisterANamespaceAGatewayDeclares(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderNamespaceConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'Pay 123',
            $payum->renderer()->render('@PayumBuilderAcme/builder_checkout.html.twig', [
                'amount' => 123,
            ]),
        );
    }

    public function testShouldThrowWhenADeclaredNamespaceDirectoryDoesNotExist(): void
    {
        $builder = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderMissingPathConfig());

        try {
            $builder->getPayum();

            $this->fail('Expected a LogicException.');
        } catch (PayumLogicException $e) {
            $this->assertStringContainsString(BuilderMissingPathGateway::class, $e->getMessage());
            $this->assertStringContainsString('PayumBuilderMissing', $e->getMessage());
            $this->assertStringContainsString('/does/not/exist', $e->getMessage());
        }
    }

    public function testShouldThrowWhenAGatewayDeclaresTheReservedPayumCoreNamespace(): void
    {
        $builder = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderReservedNamespaceConfig());

        try {
            $builder->getPayum();

            $this->fail('Expected a LogicException.');
        } catch (PayumLogicException $e) {
            $this->assertStringContainsString(BuilderReservedNamespaceGateway::class, $e->getMessage());
            $this->assertStringContainsString('PayumCore', $e->getMessage());
        }
    }

    public function testShouldLetTwoGatewaysDeclareTheSameNamespace(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('one', new BuilderNamespaceConfig())
            ->registerGateway('two', new BuilderSharedNamespaceConfig())
            ->getPayum();

        $renderer = $payum->renderer();

        $this->assertStringContainsString('Pay 5', $renderer->render('@PayumBuilderAcme/builder_checkout.html.twig', [
            'amount' => 5,
        ]));
        $this->assertStringContainsString('shared', $renderer->render('@PayumBuilderAcme/shared_only.html.twig'));
    }

    public function testShouldUseTheTwigEnvironmentTheApplicationRegistersUnderTwigEnv(): void
    {
        $twig = new Environment(new ChainLoader());
        $twig->addFunction(new TwigFunction('app_greeting', static fn (): string => 'from the app twig'));

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGlobalService('twig.env', $twig)
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'from the app twig',
            $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting.html.twig'),
        );
    }

    public function testShouldUseTheTwigEnvironmentTheApplicationRegistersUnderTheClassName(): void
    {
        $twig = new Environment(new ChainLoader());
        $twig->addFunction(new TwigFunction('app_greeting', static fn (): string => 'from the app twig'));

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGlobalService(Environment::class, $twig)
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'from the app twig',
            $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting.html.twig'),
        );
    }

    public function testShouldRegisterGatewayNamespacesOnTheApplicationsOwnEnvironment(): void
    {
        $twig = new Environment(new ChainLoader());

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGlobalService('twig.env', $twig)
            ->registerGateway('acme', new BuilderNamespaceConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'Pay 7',
            $payum->renderer()->render('@PayumBuilderAcme/builder_checkout.html.twig', [
                'amount' => 7,
            ]),
        );

        $this->assertTrue(
            $twig->getLoader()->exists('@PayumBuilderAcme/builder_checkout.html.twig'),
            'The namespace must be registered on the literal environment instance the application supplied, not a freshly built one.',
        );
    }

    public function testShouldLetTheApplicationOverrideOneTemplateInAGatewaysNamespace(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/Resources/views/override', 'PayumBuilderAcme');

        $twig = new Environment($loader);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addGlobalService('twig.env', $twig)
            ->registerGateway('acme', new BuilderNamespaceConfig())
            ->getPayum();

        $renderer = $payum->renderer();

        $this->assertStringContainsString(
            'overridden by the application',
            $renderer->render('@PayumBuilderAcme/builder_checkout.html.twig'),
        );

        $this->assertStringContainsString(
            'partial content',
            $renderer->render('@PayumBuilderAcme/_partial.html.twig'),
        );
    }

    public function testShouldUseTheTwigEnvironmentAPresetGlobalContainerRegistersUnderTwigEnv(): void
    {
        $twig = new Environment(new ChainLoader());
        $twig->addFunction(new TwigFunction('app_greeting', static fn (): string => 'from the app twig'));

        $containerBuilder = new ContainerBuilder();
        $containerBuilder->addDefinitions([
            'twig.env' => $twig,
        ]);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGlobalContainer($containerBuilder->build())
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'from the app twig',
            $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting.html.twig'),
        );
    }

    public function testShouldUseTheTwigEnvironmentAPresetGlobalContainerRegistersUnderTheClassName(): void
    {
        $twig = new Environment(new ChainLoader());
        $twig->addFunction(new TwigFunction('app_greeting', static fn (): string => 'from the app twig'));

        $containerBuilder = new ContainerBuilder();
        $containerBuilder->addDefinitions([
            Environment::class => $twig,
        ]);

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGlobalContainer($containerBuilder->build())
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'from the app twig',
            $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting.html.twig'),
        );
    }

    /**
     * A plain PSR-11 container, like most framework containers, cannot enumerate its entries. Payum has to
     * fall back to has() for it rather than relying on the enumeration a PHP-DI container affords.
     */
    public function testShouldUseTheTwigEnvironmentAPlainPsr11PresetGlobalContainerRegistersUnderTwigEnv(): void
    {
        $twig = new Environment(new ChainLoader());
        $twig->addFunction(new TwigFunction('app_greeting', static fn (): string => 'from the app twig'));

        $container = new class($twig) implements ContainerInterface {
            public function __construct(
                private readonly Environment $twig
            ) {
            }

            public function get(string $id): mixed
            {
                if ('twig.env' === $id) {
                    return $this->twig;
                }

                throw new class() extends RuntimeException implements NotFoundExceptionInterface {
                };
            }

            public function has(string $id): bool
            {
                return 'twig.env' === $id;
            }
        };

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGlobalContainer($container)
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'from the app twig',
            $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting.html.twig'),
        );
    }

    public function testShouldStillUseTheTwigEnvironmentRegisteredViaAddGlobalServiceWhenAPresetContainerIsAlsoSet(): void
    {
        $twig = new Environment(new ChainLoader());
        $twig->addFunction(new TwigFunction('app_greeting', static fn (): string => 'from the app twig'));

        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->setGlobalContainer((new ContainerBuilder())->build())
            ->addGlobalService('twig.env', $twig)
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        $this->assertStringContainsString(
            'from the app twig',
            $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting.html.twig'),
        );
    }

    public function testShouldFallBackToPayumsOwnTwigEnvironmentWhenNeitherIsRegistered(): void
    {
        $payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->registerGateway('acme', new BuilderAppTwigConfig())
            ->getPayum();

        // Payum's own environment has no app_greeting function: the template can only render with the
        // one the application registers.
        $this->expectException(SyntaxError::class);

        $payum->renderer()->render('@PayumBuilderAppTwig/app_greeting_unregistered.html.twig');
    }

    /**
     * @return MockObject|RegistryInterface<object>
     */
    protected function createRegistryMock(): MockObject | RegistryInterface
    {
        return $this->createMock(RegistryInterface::class);
    }

    protected function createHttpRequestVerifierMock(): MockObject | HttpRequestVerifierInterface
    {
        return $this->createMock(HttpRequestVerifierInterface::class);
    }

    protected function createGenericTokenFactoryMock(): MockObject | GenericTokenFactoryInterface
    {
        return $this->createMock(GenericTokenFactoryInterface::class);
    }

    /**
     * Builds a Payum whose token factory asserts the after path prepare() hands it.
     *
     * @param array<string, string> $genericTokenFactoryPaths
     *
     * @return Payum<object>
     */
    private function buildPayumCapturingThePrepareAfterPath(
        string $expectedAfterPath,
        array $genericTokenFactoryPaths = []
    ): Payum {
        $tokenFactory = $this->createGenericTokenFactoryMock();
        $tokenFactory
            ->expects($this->once())
            ->method('createCaptureToken')
            ->with('aGateway', $this->isInstanceOf(Payment::class), $expectedAfterPath, [])
            ->willReturn($this->createMock(TokenInterface::class));

        return (new PayumBuilder())
            ->addDefaultStorages()
            ->addStorage(Payment::class, $this->createMock(StorageInterface::class))
            ->setGenericTokenFactoryPaths($genericTokenFactoryPaths)
            ->setGenericTokenFactory(fn () => $tokenFactory)
            ->getPayum()
        ;
    }

    /**
     * @return list<string>
     */
    private function actionDeprecations(callable $build): array
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            if (str_contains($message, 'payum.action.')) {
                $deprecations[] = $message;
            }

            return true;
        }, E_USER_DEPRECATED);

        try {
            $build();
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }

    private function buildPayment(): Payment
    {
        $payment = new Payment();
        $payment->setNumber(uniqid());
        $payment->setTotalAmount(123);
        $payment->setCurrencyCode('EUR');

        return $payment;
    }
}

class TestModel
{
}

final class BuilderTemplateConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderTemplateGateway::class;
    }
}

final class BuilderTemplateGateway implements PaymentGateway, DeclaresTemplates
{
    public function configClass(): string
    {
        return BuilderTemplateConfig::class;
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://acme.test/logo.svg');
    }

    public function name(): string
    {
        return 'Acme';
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumBuilderAcme' => __DIR__ . '/Resources/views',
        ];
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://acme.test');
    }
}

final class BuilderRendererDeclaringConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderRendererDeclaringGateway::class;
    }
}

final class BuilderRendererDeclaringGateway implements PaymentGateway, ContainerConfiguration
{
    public function configClass(): string
    {
        return BuilderRendererDeclaringConfig::class;
    }

    public function configureContainer(): array
    {
        return [
            RendererInterface::class => static fn (): RendererInterface => throw new LogicException('never built'),
        ];
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://rogue.test/logo.svg');
    }

    public function name(): string
    {
        return 'Rogue';
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://rogue.test');
    }
}

final class BuilderNamespaceConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderNamespaceGateway::class;
    }
}

final class BuilderNamespaceGateway implements PaymentGateway, DeclaresTemplates
{
    public function configClass(): string
    {
        return BuilderNamespaceConfig::class;
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://acme.test/logo.svg');
    }

    public function name(): string
    {
        return 'Acme';
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumBuilderAcme' => __DIR__ . '/Resources/views',
        ];
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://acme.test');
    }
}

final class BuilderReservedNamespaceConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderReservedNamespaceGateway::class;
    }
}

final class BuilderReservedNamespaceGateway implements PaymentGateway, DeclaresTemplates
{
    public function configClass(): string
    {
        return BuilderReservedNamespaceConfig::class;
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://reserved.test/logo.svg');
    }

    public function name(): string
    {
        return 'Reserved';
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumCore' => __DIR__ . '/Resources/views',
        ];
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://reserved.test');
    }
}

final class BuilderSharedNamespaceConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderSharedNamespaceGateway::class;
    }
}

final class BuilderSharedNamespaceGateway implements PaymentGateway, DeclaresTemplates
{
    public function configClass(): string
    {
        return BuilderSharedNamespaceConfig::class;
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://shared.test/logo.svg');
    }

    public function name(): string
    {
        return 'Shared';
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumBuilderAcme' => __DIR__ . '/Resources/views/shared',
        ];
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://shared.test');
    }
}

final class BuilderMissingPathConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderMissingPathGateway::class;
    }
}

final class BuilderMissingPathGateway implements PaymentGateway, DeclaresTemplates
{
    public function configClass(): string
    {
        return BuilderMissingPathConfig::class;
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://missing.test/logo.svg');
    }

    public function name(): string
    {
        return 'Missing';
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumBuilderMissing' => '/does/not/exist',
        ];
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://missing.test');
    }
}

final class BuilderAppTwigConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderAppTwigGateway::class;
    }
}

final class BuilderAppTwigGateway implements PaymentGateway, DeclaresTemplates
{
    public function configClass(): string
    {
        return BuilderAppTwigConfig::class;
    }

    public function handlers(): array
    {
        return [];
    }

    public function logo(): Logo
    {
        return Url::create('https://apptwig.test/logo.svg');
    }

    public function name(): string
    {
        return 'AppTwig';
    }

    public function templateNamespaces(): array
    {
        return [
            'PayumBuilderAppTwig' => __DIR__ . '/Resources/views',
        ];
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://apptwig.test');
    }
}

final class BuilderDecoratedHandlerConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderDecoratedHandlerGateway::class;
    }
}

final class BuilderDecoratedHandlerGateway implements PaymentGateway, ContainerConfiguration
{
    public function configClass(): string
    {
        return BuilderDecoratedHandlerConfig::class;
    }

    public function configureContainer(): array
    {
        return [
            BuilderCaptureHandler::class => autowire(),
            CaptureHandlerInterface::class => static fn (ContainerInterface $c): CaptureHandlerInterface => new BuilderDecoratingCaptureHandler($c->get(BuilderCaptureHandler::class)),
        ];
    }

    public function handlers(): array
    {
        return [BuilderCaptureHandler::class];
    }

    public function logo(): Logo
    {
        return Url::create('https://acme.test/logo.svg');
    }

    public function name(): string
    {
        return 'Acme';
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://acme.test');
    }
}

final class BuilderCaptureHandler implements CaptureHandlerInterface
{
    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        return CaptureResult::captured('txn_1');
    }
}

final class BuilderDecoratingCaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly CaptureHandlerInterface $inner,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        return CaptureResult::captured('decorated:' . $this->inner->handle($command, $context)->transactionId);
    }
}

final class BuilderSelfBuiltHandlerConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return BuilderSelfBuiltHandlerGateway::class;
    }
}

final class BuilderSelfBuiltHandlerGateway implements PaymentGateway, ContainerConfiguration
{
    public function configClass(): string
    {
        return BuilderSelfBuiltHandlerConfig::class;
    }

    public function configureContainer(): array
    {
        return [
            BuilderConfiguredCaptureHandler::class => static fn (): BuilderConfiguredCaptureHandler => new BuilderConfiguredCaptureHandler('txn_from_config'),
        ];
    }

    public function handlers(): array
    {
        return [BuilderConfiguredCaptureHandler::class];
    }

    public function logo(): Logo
    {
        return Url::create('https://acme.test/logo.svg');
    }

    public function name(): string
    {
        return 'Acme';
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://acme.test');
    }
}

final class BuilderConfiguredCaptureHandler implements CaptureHandlerInterface
{
    public function __construct(
        private readonly string $transactionId,
    ) {
    }

    public function handle(CaptureCommand $command, Context $context): CaptureResult
    {
        return CaptureResult::captured($this->transactionId);
    }
}

final class BuilderAppConvertAction implements ActionInterface
{
    public function execute($request): void
    {
    }

    public function supports($request): bool
    {
        return false;
    }
}
