<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests\Fixture;

use Payum\Core\Gateway;
use Payum\Core\Model\Customer;
use Payum\Core\Model\Payment;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Model\Subscription;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Security\TokenPurpose;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Stripe\StripeJsConfig;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function hash_hmac;
use function json_encode;
use function sys_get_temp_dir;
use function time;
use function uniqid;

abstract class StripeJsTestCase extends TestCase
{
    protected FakeStripe $stripe;

    /**
     * @var Payum<object>
     */
    protected Payum $payum;

    /**
     * @var list<object>
     */
    protected array $events = [];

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
        $this->stripe = FakeStripe::install();
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->events[] = $event;

            return $event;
        });
        $this->payum = (new PayumBuilder())
            ->addGlobalService(EventDispatcherInterface::class, $dispatcher)
            ->addDefaultStorages()
            ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
            ->addStorage(StoredPaymentMethod::class, new FilesystemStorage(sys_get_temp_dir(), StoredPaymentMethod::class))
            ->addStorage(Subscription::class, new FilesystemStorage(sys_get_temp_dir(), Subscription::class))
            ->registerGateway('stripe_js', new StripeJsConfig('pk_test_1', 'sk_test_1', 'whsec_1'))
            ->getPayum();
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        $_SERVER = $this->server;
    }

    protected function gateway(): Gateway
    {
        $gateway = $this->payum->getGateway('stripe_js');
        $this->assertInstanceOf(Gateway::class, $gateway);

        return $gateway;
    }

    protected function payment(?StoredPaymentMethod $method = null): Payment
    {
        $payment = new Payment();
        $payment->setNumber(uniqid('payment-', true));
        $payment->setTotalAmount(1234);
        $payment->setCurrencyCode('EUR');
        $payment->setDescription('Two "blue" shirts');
        $payment->setStoredPaymentMethod($method);
        $payment->setCustomer($method?->getCustomer());

        return $payment;
    }

    protected function method(?string $reference = null, ?string $customerId = 'cus_1'): StoredPaymentMethod
    {
        $customer = new Customer();
        $customer->setCustomerId('42');

        if (null !== $customerId) {
            $customer->setGatewayCustomerId('stripe_js', $customerId);
        }

        $method = new StoredPaymentMethod();
        $method->setGatewayName('stripe_js');
        $method->setCustomer($customer);

        if (null !== $reference) {
            $method->apply(StoredPaymentMethodDetails::active($reference));
        }

        return $method;
    }

    protected function token(TokenPurpose $purpose, object $subject): TokenInterface
    {
        $this->payum->getStorage($subject::class)->update($subject);

        return $this->payum->getTokenIssuer()->create($purpose, 'stripe_js', $subject, 'https://shop.example.com/thank-you');
    }

    /**
     * @param array<string, mixed> $object
     */
    protected function webhook(string $type, array $object): Response
    {
        $body = json_encode([
            'id' => 'evt_1',
            'object' => 'event',
            'type' => $type,
            'data' => [
                'object' => $object,
            ],
        ], JSON_THROW_ON_ERROR);
        $time = time();

        return $this->payum->webhook('stripe_js', Request::create('https://shop.example.com/webhooks/stripe', 'POST', server: [
            'HTTP_STRIPE_SIGNATURE' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, 'whsec_1'),
        ], content: $body));
    }

    /**
     * @return list<string>
     */
    protected function calls(): array
    {
        return array_map(static fn (array $sent): string => $sent['method'] . ' ' . $sent['path'], $this->stripe->sent);
    }

    protected function assertShowsPage(Response $response, string $clientSecret, string $mode = 'payment'): void
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('data-client-secret="' . $clientSecret . '"', (string) $response->getContent());
        $this->assertStringContainsString('data-mode="' . $mode . '"', (string) $response->getContent());
    }

    protected function assertRedirectsToShop(Response $response): void
    {
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith('https://shop.example.com/thank-you', (string) $response->headers->get('Location'));
    }

    protected function assertKeepsNoSecret(object $subject): void
    {
        $this->assertStringNotContainsString('secret', serialize($subject));
    }
}
