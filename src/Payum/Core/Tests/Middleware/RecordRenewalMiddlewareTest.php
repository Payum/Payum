<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Middleware;

use DateTimeImmutable;
use DI\Container;
use Http\Discovery\Psr17FactoryDiscovery;
use League\Uri\Uri;
use Money\Money;
use Payum\Core\Command\CreateSubscriptionCommand;
use Payum\Core\Command\NotifyCommand;
use Payum\Core\Config\GatewayConfig;
use Payum\Core\CoreGatewayFactory;
use Payum\Core\Event\StatusChanged;
use Payum\Core\Event\SubscriptionPaymentFailed;
use Payum\Core\Event\SubscriptionPaymentSucceeded;
use Payum\Core\Event\SubscriptionStatusChanged;
use Payum\Core\Exception\LogicException;
use Payum\Core\Gateway;
use Payum\Core\Gateway\GatewayInterface as PaymentGateway;
use Payum\Core\Handler\Context;
use Payum\Core\Handler\CreateSubscriptionHandlerInterface;
use Payum\Core\Handler\NotifyHandlerInterface;
use Payum\Core\Handler\WebhookEvent;
use Payum\Core\Legacy\UndescribedGateway;
use Payum\Core\Metadata\Logo;
use Payum\Core\Metadata\Logo\Url;
use Payum\Core\Middleware\Pipeline;
use Payum\Core\Middleware\RecordRenewalMiddleware;
use Payum\Core\Model\Customer;
use Payum\Core\Model\Identity;
use Payum\Core\Model\Payment;
use Payum\Core\Model\PaymentInterface;
use Payum\Core\Model\Subscription;
use Payum\Core\Model\SubscriptionInterface;
use Payum\Core\Model\Token;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Reference\InMemoryReferenceIndex;
use Payum\Core\Registry\StorageRegistryInterface;
use Payum\Core\Result\NotifyResult;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Renewal;
use Payum\Core\Result\SubscriptionDetails;
use Payum\Core\Result\SubscriptionResult;
use Payum\Core\Result\SubscriptionStatus;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Security\TokenIssuerInterface;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Core\Subscription\RenewalPaymentFactoryInterface;
use Payum\Core\Subscription\StorageRenewalPaymentFactory;
use Payum\Core\Tests\Mocks\Event\RecordingEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Request;

final class RecordRenewalMiddlewareTest extends TestCase
{
    private string $dir;

    private RecordingEventDispatcher $events;

    private InMemoryReferenceIndex $index;

    protected function setUp(): void
    {
        $_SERVER = [
            'HTTP_HOST' => 'payum.dev',
        ];

        // Payments are stored by a generated id here, so a second payment for one renewal shows up as a
        // second file.
        $this->dir = sys_get_temp_dir() . '/payum-renewal-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->events = new RecordingEventDispatcher();
        $this->index = new InMemoryReferenceIndex();
        AcmeRenewalCreateHandler::$renewal = null;
        AcmeRenewalNotifyHandler::$namesTheRenewal = false;
        AcmeRenewalNotifyHandler::$result = null;
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testShouldCreateAPaymentForARenewal(): void
    {
        $customer = new Customer();
        $customer->setCustomerId('cus_1');
        $customer->setEmail('jane@example.com');
        $subscription = new Subscription();
        $subscription->setCustomer($customer);
        $subscription->setDescription('Gold plan');
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured, isFirst: true);

        $payum = $this->payum();
        $payum->getStorage(Subscription::class)->update($subscription);
        $payum->getGateway('acme')->execute(CreateSubscriptionCommand::forSubscription($subscription));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertEquals(Money::EUR(1500), $payments[0]->getMoney());
        $this->assertSame('in_1', $payments[0]->getNumber());
        $this->assertSame('Gold plan', $payments[0]->getDescription());
        $this->assertSame('cus_1', $payments[0]->getClientId());
        $this->assertSame('jane@example.com', $payments[0]->getClientEmail());
        $this->assertSame(PaymentStatus::Captured, $payments[0]->getStatus());
        $this->assertInstanceOf(SubscriptionInterface::class, $payments[0]->getSubscription());
        $this->assertSame('sub_1', $payments[0]->getSubscription()->getReference());

        $events = $this->events->ofType(StatusChanged::class);
        $this->assertCount(1, $events);
        $this->assertSame(PaymentStatus::New, $events[0]->from);
        $this->assertSame(PaymentStatus::Captured, $events[0]->to);
    }

    public function testARedeliveredRenewalShouldNotCreateASecondPayment(): void
    {
        $payum = $this->subscribed();
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_2', Money::EUR(1500), PaymentStatus::Captured);

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $this->assertCount(1, $this->payments());
        $this->assertCount(1, $this->events->ofType(StatusChanged::class));
    }

    public function testAPaidRetryShouldUpdateTheFailedRenewal(): void
    {
        $payum = $this->subscribed();

        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Failed);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame(PaymentStatus::Captured, $payments[0]->getStatus());

        $events = $this->events->ofType(StatusChanged::class);
        $this->assertCount(2, $events);
        $this->assertSame(PaymentStatus::Failed, $events[1]->from);
        $this->assertSame(PaymentStatus::Captured, $events[1]->to);
    }

    public function testShouldKeepTheDetailsTheGatewayReports(): void
    {
        $payum = $this->subscribed();

        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Failed, details: [
            'charge' => 'ch_1',
        ]);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        $this->assertSame([
            'charge' => 'ch_1',
        ], $this->payments()[0]->getDetails());

        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured, details: [
            'charge' => 'ch_2',
        ]);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame([
            'charge' => 'ch_2',
        ], $payments[0]->getDetails());
    }

    /**
     * @dataProvider provideStatusesAfterACapture
     */
    public function testARedeliveredRenewalShouldNotUndoWhatHappenedToThePaymentSince(PaymentStatus $status): void
    {
        $payum = $this->subscribed();
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured, details: [
            'refunded' => 0,
        ]);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        $payment = $this->payments()[0];
        $payment->setStatus($status);
        $payment->setDetails([
            'refunded' => 1500,
        ]);
        $payum->getStorage(Payment::class)->update($payment);
        $this->events->dispatched = [];

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame($status, $payments[0]->getStatus());
        $this->assertSame([
            'refunded' => 1500,
        ], $payments[0]->getDetails());
        $this->assertCount(0, $this->events->ofType(StatusChanged::class));
        $this->assertCount(0, $this->events->ofType(SubscriptionPaymentSucceeded::class));
    }

    /**
     * @return iterable<string, array{PaymentStatus}>
     */
    public static function provideStatusesAfterACapture(): iterable
    {
        yield 'captured' => [PaymentStatus::Captured];
        yield 'refunded in part' => [PaymentStatus::PartiallyRefunded];
        yield 'refunded' => [PaymentStatus::Refunded];
        yield 'disputed' => [PaymentStatus::Disputed];
        yield 'charged back' => [PaymentStatus::ChargedBack];
    }

    public function testShouldFindTheRenewalPaymentByItsOtherReferences(): void
    {
        $payum = $this->subscribed();
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured, references: ['ch_1']);

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $invoice = $this->index->find(AcmeRenewalGateway::class, 'in_1')?->getIdentity();
        $this->assertSame(Payment::class, $invoice?->getClass());
        $this->assertEquals($invoice, $this->index->find(AcmeRenewalGateway::class, 'ch_1')?->getIdentity());
    }

    public function testARedeliveredRenewalThatNamesItsTransactionShouldNotCreateASecondPayment(): void
    {
        $payum = $this->subscribed();
        AcmeRenewalNotifyHandler::$namesTheRenewal = true;
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_2', Money::EUR(1500), PaymentStatus::Captured);

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $this->assertCount(1, $this->payments());
        $this->assertCount(1, $this->events->ofType(StatusChanged::class));
        $this->assertCount(1, $this->events->ofType(SubscriptionPaymentSucceeded::class));
    }

    public function testAPaidRetryThatNamesItsTransactionShouldUpdateTheFailedRenewal(): void
    {
        $payum = $this->subscribed();
        AcmeRenewalNotifyHandler::$namesTheRenewal = true;

        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Failed);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame(PaymentStatus::Captured, $payments[0]->getStatus());
        $this->assertCount(2, $this->events->ofType(StatusChanged::class));
        $this->assertCount(1, $this->events->ofType(SubscriptionPaymentFailed::class));
        $this->assertCount(1, $this->events->ofType(SubscriptionPaymentSucceeded::class));
    }

    public function testOneNotificationShouldRecordTheSubscriptionAndItsRenewalTogether(): void
    {
        $payum = $this->subscribed();
        $periodEnd = new DateTimeImmutable('2026-12-21');
        AcmeRenewalNotifyHandler::$result = NotifyResult::handled(PaymentStatus::Captured, transactionId: 'in_1')
            ->withSubscription(new SubscriptionDetails(SubscriptionStatus::PastDue, 'sub_1', $periodEnd))
            ->withRenewal(new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured));

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame(PaymentStatus::Captured, $payments[0]->getStatus());
        $subscription = $payments[0]->getSubscription();
        $this->assertInstanceOf(SubscriptionInterface::class, $subscription);
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->getStatus());
        $this->assertEquals($periodEnd, $subscription->getCurrentPeriodEnd());
        $this->assertSame(Payment::class, $this->index->find(AcmeRenewalGateway::class, 'in_1')?->getIdentity()->getClass());
        $this->assertSame(Subscription::class, $this->index->find(AcmeRenewalGateway::class, 'sub_1')?->getIdentity()->getClass());
        $this->assertCount(1, $this->events->ofType(StatusChanged::class));
        $this->assertCount(1, $this->events->ofType(SubscriptionPaymentSucceeded::class));
        $this->assertCount(1, $this->events->ofType(SubscriptionStatusChanged::class));
    }

    public function testTheApplicationCanSupplyTheFactory(): void
    {
        $factory = new class() implements RenewalPaymentFactoryInterface {
            public function create(SubscriptionInterface $subscription, Renewal $renewal): PaymentInterface
            {
                $payment = new Payment();
                $payment->setNumber('order-for-' . $renewal->transactionId);
                $payment->setDetails([
                    'order' => 7,
                ]);

                return $payment;
            }
        };
        $payum = $this->subscribed(static fn (PayumBuilder $builder): PayumBuilder => $builder->setRenewalPaymentFactory($factory));
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured, details: [
            'charge' => 'ch_1',
        ]);

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame('order-for-in_1', $payments[0]->getNumber());
        $this->assertSame([
            'order' => 7,
            'charge' => 'ch_1',
        ], $payments[0]->getDetails());
        $this->assertSame(PaymentStatus::Captured, $payments[0]->getStatus());
    }

    public function testShouldUseThePaymentClassTheApplicationChose(): void
    {
        $payum = $this->subscribed(static fn (PayumBuilder $builder): PayumBuilder => $builder->setRenewalPaymentClass(AcmeRenewalPayment::class), AcmeRenewalPayment::class);
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured);

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertInstanceOf(AcmeRenewalPayment::class, $payments[0]);
        $this->assertSame(PaymentStatus::Captured, $payments[0]->getStatus());
    }

    public function testShouldReplaceAPaymentThatNoLongerLoads(): void
    {
        $payum = $this->subscribed();
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured);
        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));
        $storage = $payum->getStorage(Payment::class);
        $deleted = $this->index->find(AcmeRenewalGateway::class, 'in_1')?->getIdentity();
        $this->assertNotNull($deleted);
        $storage->delete($storage->find($deleted));

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $this->assertCount(1, $this->payments());
        $identity = $this->index->find(AcmeRenewalGateway::class, 'in_1')?->getIdentity();
        $this->assertNotNull($identity);
        $this->assertNotSame($deleted->getId(), $identity->getId());
        $this->assertInstanceOf(Payment::class, $storage->find($identity));
    }

    public function testShouldReplaceAPaymentWhoseClassHasNoStorageAnyMore(): void
    {
        $payum = $this->subscribed();
        $this->index->record(AcmeRenewalGateway::class, 'in_1', 'acme', new Identity('gone', Customer::class));
        AcmeRenewalCreateHandler::$renewal = new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured);

        $payum->webhook('acme', Request::create('https://payum.dev/webhooks/acme', 'POST'));

        $this->assertCount(1, $this->payments());
        $this->assertSame(Payment::class, $this->index->find(AcmeRenewalGateway::class, 'in_1')?->getIdentity()->getClass());
    }

    public function testShouldRefuseARenewalWithNoSubscription(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no subscription');

        $this->process(null, 'acme', true);
    }

    public function testShouldRefuseARenewalOnAGatewayWithoutAName(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('not registered under a name');

        $this->process(new Subscription(), null, true);
    }

    public function testShouldRefuseARenewalOnAGatewayWithoutStorage(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no storage');

        $this->process(new Subscription(), 'acme', false);
    }

    public function testShouldBeInTheDefaultPipeline(): void
    {
        $resolved = CoreGatewayFactory::defaultMiddleware()->resolve(
            new Container((new CoreGatewayFactory())->createConfig([]))
        );

        $this->assertContains(RecordRenewalMiddleware::class, array_map(static fn (object $m): string => $m::class, $resolved));
    }

    /**
     * A gateway whose subscription sub_1 is already created, with no charge taken.
     *
     * @param (callable(PayumBuilder): PayumBuilder)|null $configure
     *
     * @return Payum<object>
     */
    private function subscribed(?callable $configure = null, string $paymentClass = Payment::class): Payum
    {
        $payum = $this->payum($configure, $paymentClass);
        $subscription = new Subscription();
        $payum->getStorage(Subscription::class)->update($subscription);
        $payum->getGateway('acme')->execute(CreateSubscriptionCommand::forSubscription($subscription));
        $this->events->dispatched = [];

        return $payum;
    }

    /**
     * @param (callable(PayumBuilder): PayumBuilder)|null $configure
     * @param class-string<Payment> $paymentClass the only payment class given a storage
     *
     * @return Payum<object>
     */
    private function payum(?callable $configure = null, string $paymentClass = Payment::class): Payum
    {
        /** @var FilesystemStorage<TokenInterface> $tokens */
        $tokens = new FilesystemStorage(sys_get_temp_dir(), Token::class, 'hash');
        $builder = (new PayumBuilder())
            ->addStorage($paymentClass, new FilesystemStorage($this->dir, $paymentClass))
            ->addStorage(Subscription::class, new FilesystemStorage(sys_get_temp_dir(), Subscription::class))
            ->setTokenStorage($tokens)
            ->setReferenceIndex($this->index)
            ->addGlobalService(EventDispatcherInterface::class, $this->events)
            ->addGlobalService(ServerRequestInterface::class, Psr17FactoryDiscovery::findServerRequestFactory()
                ->createServerRequest('POST', 'https://payum.dev/webhooks/acme'))
            ->registerGateway('acme', new AcmeRenewalConfig());

        return ($configure ? $configure($builder) : $builder)->getPayum();
    }

    /**
     * @return list<Payment>
     */
    private function payments(): array
    {
        return array_map(static fn (string $file): Payment => unserialize((string) file_get_contents($file)), glob($this->dir . '/*') ?: []);
    }

    private function process(?Subscription $subscription, ?string $gatewayName, bool $withStorages): void
    {
        $storages = $withStorages ? $this->createMock(StorageRegistryInterface::class) : null;
        $command = null === $subscription
            ? CreateSubscriptionCommand::forToken($this->createMock(TokenInterface::class))
            : CreateSubscriptionCommand::forSubscription($subscription);
        $middleware = new RecordRenewalMiddleware(
            $this->index,
            $storages,
            null === $storages ? null : new StorageRenewalPaymentFactory($storages),
        );

        (new Pipeline([$middleware]))->process(
            $command,
            new Context(
                $this->createMock(Gateway::class),
                $command,
                new UndescribedGateway('acme'),
                $this->createMock(ServerRequestInterface::class),
                $this->createMock(TokenIssuerInterface::class),
                $subscription,
                null,
                [],
                $gatewayName,
            ),
            static fn (): SubscriptionResult => SubscriptionResult::active(new SubscriptionDetails(SubscriptionStatus::Active, 'sub_1'))
                ->withRenewal(new Renewal('in_1', Money::EUR(1500), PaymentStatus::Captured)),
        );
    }
}

class AcmeRenewalPayment extends Payment
{
}

final class AcmeRenewalConfig implements GatewayConfig
{
    public function getGatewayClass(): string
    {
        return AcmeRenewalGateway::class;
    }
}

final class AcmeRenewalGateway implements PaymentGateway
{
    public function configClass(): string
    {
        return AcmeRenewalConfig::class;
    }

    public function handlers(): array
    {
        return [AcmeRenewalCreateHandler::class, AcmeRenewalNotifyHandler::class];
    }

    public function logo(): Logo
    {
        return Url::create('https://acme.test/logo.svg');
    }

    public function name(): string
    {
        return 'Acme Renewals';
    }

    public function websiteUrl(): Uri
    {
        return Uri::new('https://acme.test');
    }
}

final class AcmeRenewalCreateHandler implements CreateSubscriptionHandlerInterface
{
    public static ?Renewal $renewal = null;

    public function handle(CreateSubscriptionCommand $command, Context $context): SubscriptionResult
    {
        $result = SubscriptionResult::active(new SubscriptionDetails(SubscriptionStatus::Active, 'sub_1'));

        return self::$renewal instanceof Renewal ? $result->withRenewal(self::$renewal) : $result;
    }
}

final class AcmeRenewalNotifyHandler implements NotifyHandlerInterface
{
    public static bool $namesTheRenewal = false;

    public static ?NotifyResult $result = null;

    public function handle(NotifyCommand $command, WebhookEvent $event, Context $context): NotifyResult
    {
        if (self::$result instanceof NotifyResult) {
            return self::$result;
        }

        $renewal = AcmeRenewalCreateHandler::$renewal ?? throw new LogicException('No renewal to report.');

        return NotifyResult::handled(transactionId: self::$namesTheRenewal ? $renewal->transactionId : null)->withRenewal($renewal);
    }

    public function verify(ServerRequestInterface $request): WebhookEvent
    {
        return WebhookEvent::verified([], 'evt_1', 'invoice.paid', null, 'sub_1');
    }
}
