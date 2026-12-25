<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use ArrayObject;
use Nyholm\Psr7\ServerRequest;
use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\Initiator;
use Payum\Core\Command\RefundCommand;
use Payum\Core\Command\SavePaymentMethodCommand;
use Payum\Core\Command\SyncCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Gateway;
use Payum\Core\Gateway\Capability;
use Payum\Core\Model\Customer;
use Payum\Core\Model\Payment;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Reference\InMemoryReferenceIndex;
use Payum\Core\Reply\HttpRedirect;
use Payum\Core\Request\Capture;
use Payum\Core\Request\GetHumanStatus;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Security\TokenPurpose;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Stripe\StripeCheckoutConfig;
use Payum\Stripe\StripeJsConfig;
use Payum\Stripe\StripeState;
use Payum\Stripe\Tests\Fixture\FakeStripe;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\CurlClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use function array_column;
use function hash_hmac;
use function json_encode;
use function parse_str;
use function parse_url;
use function sys_get_temp_dir;
use function time;
use function uniqid;

final class StripeCheckoutGatewayTest extends TestCase
{
    private const PAGE = 'https://checkout.stripe.com/c/pay/cs_1';

    private const SHOP = 'https://shop.example.com/';

    private FakeStripe $stripe;

    private InMemoryReferenceIndex $references;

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
        $this->stripe = FakeStripe::install();
        $this->references = new InMemoryReferenceIndex();
        $this->payum = $this->build(self::SHOP);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        $_SERVER = $this->server;
    }

    public function testShouldDeclareWhatItCanDo(): void
    {
        $capabilities = $this->gateway()->capabilities();

        foreach ([
            Capability::Capture,
            Capability::Authorize,
            Capability::Refund,
            Capability::Cancel,
            Capability::Sync,
            Capability::Webhooks,
            Capability::SavePaymentMethod,
            Capability::DeletePaymentMethod,
            Capability::PartialCapture,
            Capability::PartialRefund,
            Capability::MultiCurrency,
            Capability::StoredPaymentMethods,
            Capability::Recurring,
            Capability::ThreeDSecure,
        ] as $capability) {
            $this->assertContains($capability, $capabilities);
        }
    }

    public function testShouldSendTheCustomerToStripe(): void
    {
        $this->stripe->willAnswer(FakeStripe::session('open'));

        $payment = $this->payment();
        $payment->setDescription('A blue shirt');
        $payment->setClientEmail('jane@example.com');
        $token = $this->token($payment);

        $this->assertRedirectsTo(self::PAGE, $this->visit($token->getTargetUrl()));

        $params = $this->stripe->sent[0]['params'];
        $reference = $params['metadata']['payum_reference'];
        $this->assertStringStartsWith('py_', $reference);
        $this->assertSame([
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => 1234,
                    'product_data' => [
                        'name' => 'A blue shirt',
                    ],
                ],
            ]],
            'payment_intent_data' => [
                'capture_method' => 'automatic',
                'description' => 'A blue shirt',
                'metadata' => [
                    'payum_reference' => $reference,
                ],
            ],
            'metadata' => [
                'payum_reference' => $reference,
            ],
            'customer_email' => 'jane@example.com',
            'success_url' => $token->getTargetUrl() . '&stripe_checkout=completed',
            'cancel_url' => $token->getTargetUrl() . '&stripe_checkout=left',
        ], $params);

        $payment = $this->reload($payment);
        $this->assertSame(PaymentStatus::Pending, $payment->getStatus());
        $this->assertSame('cs_1', $payment->getDetails()[StripeState::SESSION]['id']);
    }

    public function testShouldNameThePurchaseAfterThePaymentWithoutADescriptionAndSkipABadEmail(): void
    {
        $this->stripe->willAnswer(FakeStripe::session('open'));

        $payment = $this->payment();
        $payment->setClientEmail('not an email');
        $this->visit($this->token($payment)->getTargetUrl());

        $params = $this->stripe->sent[0]['params'];
        $this->assertSame('Payment ' . $payment->getNumber(), $params['line_items'][0]['price_data']['product_data']['name']);
        $this->assertArrayNotHasKey('customer_email', $params);
    }

    public function testShouldOpenThePageForACustomerStripeKnows(): void
    {
        $this->stripe->willAnswer(FakeStripe::session('open'));

        $payment = $this->payment();
        $payment->setClientEmail('jane@example.com');
        $payment->setCustomer($this->customer('cus_1'));
        $this->visit($this->token($payment)->getTargetUrl());

        $this->assertSame('cus_1', $this->stripe->sent[0]['params']['customer']);
        $this->assertArrayNotHasKey('customer_email', $this->stripe->sent[0]['params']);
        $this->assertArrayNotHasKey('setup_future_usage', $this->stripe->sent[0]['params']['payment_intent_data']);
    }

    public function testShouldNotOpenAPageWithoutAToken(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('it needs a token');

        $this->gateway()->execute(CaptureCommand::forPayment($this->payment()));
    }

    public function testShouldCaptureWhenTheCustomerComesBack(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->paidSession());

        $response = $this->visit($token->getTargetUrl() . '&stripe_checkout=completed');

        $this->assertRedirectsTo((string) $token->getAfterUrl(), $response);
        $payment = $this->reload($payment);
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());
        $this->assertStringNotContainsString('secret', (string) json_encode($payment->getDetails()));
        $this->assertSame('/v1/checkout/sessions/cs_1', $this->stripe->sent[1]['path']);
    }

    public function testShouldNotTrustTheReturnUrl(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->session('open', $token));

        $this->assertRedirectsTo(self::PAGE, $this->visit($token->getTargetUrl() . '&stripe_checkout=completed&payment_status=paid'));
        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());
    }

    public function testShouldSendTheCustomerBackToAPageThatIsStillOpen(): void
    {
        [, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->session('open', $token, [
            'payment_intent' => FakeStripe::intent('requires_payment_method'),
        ]));

        $this->assertRedirectsTo(self::PAGE, $this->visit($token->getTargetUrl()));
        $this->assertCount(2, $this->stripe->sent);
    }

    /**
     * @dataProvider provideStaleSessions
     *
     * @param array<string, mixed> $overrides
     */
    public function testShouldReplaceAPageThatIsOutOfDate(array $overrides): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->session('open', $token, $overrides));
        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->stripe->willAnswer(FakeStripe::session('open', [
            'id' => 'cs_2',
            'url' => 'https://checkout.stripe.com/c/pay/cs_2',
        ]));

        $this->assertRedirectsTo('https://checkout.stripe.com/c/pay/cs_2', $this->visit($token->getTargetUrl()));
        $this->assertSame('/v1/checkout/sessions/cs_1/expire', $this->stripe->sent[2]['path']);
        $this->assertSame('cs_2', $this->reload($payment)->getDetails()[StripeState::SESSION]['id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideStaleSessions(): iterable
    {
        yield 'the amount changed' => [[
            'amount_total' => 999,
        ]];
        yield 'the currency changed' => [[
            'currency' => 'usd',
        ]];
        yield 'it returns to an older token' => [[
            'success_url' => 'https://shop.example.com/capture.php?payum_token=old&stripe_checkout=completed',
        ]];
    }

    public function testShouldCancelWhenTheCustomerLeavesThePage(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->session('open', $token));
        $this->stripe->willAnswer(FakeStripe::session('expired'));

        $response = $this->visit($token->getTargetUrl() . '&stripe_checkout=left');

        $this->assertRedirectsTo((string) $token->getAfterUrl(), $response);
        $this->assertSame('/v1/checkout/sessions/cs_1/expire', $this->stripe->sent[2]['path']);
        $this->assertSame(PaymentStatus::Canceled, $this->reload($payment)->getStatus());

        // Reloading the page the customer came back to opens nothing.
        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->assertRedirectsTo((string) $token->getAfterUrl(), $this->visit($token->getTargetUrl() . '&stripe_checkout=left'));

        // Stripe reports the expiry too, which does not turn the cancellation into something else.
        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->webhook('checkout.session.expired', FakeStripe::session('expired'));
        $this->assertSame(PaymentStatus::Canceled, $this->reload($payment)->getStatus());

        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->stripe->willAnswer(FakeStripe::session('open'));
        $this->assertRedirectsTo(self::PAGE, $this->visit($token->getTargetUrl()));
    }

    public function testShouldNotCancelAPaymentMadeJustBeforeTheCustomerLeft(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->session('open', $token));
        $this->stripe->willAnswer($this->invalidRequest(), 400);
        $this->stripe->willAnswer($this->paidSession());

        $this->visit($token->getTargetUrl() . '&stripe_checkout=left');

        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldOpenANewPageWhenTheLastOneExpired(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer(FakeStripe::session('expired', [
            'payment_intent' => FakeStripe::intent('canceled'),
        ]));
        $this->stripe->willAnswer(FakeStripe::session('open', [
            'id' => 'cs_2',
        ]));

        $this->assertRedirectsTo(self::PAGE, $this->visit($token->getTargetUrl()));

        $details = $this->reload($payment)->getDetails();
        $this->assertSame('cs_2', $details[StripeState::SESSION]['id']);
        $this->assertArrayNotHasKey(StripeState::INTENT, $details);

        // The PaymentIntent of the page that expired says nothing about the payment any more.
        $this->stripe->willAnswer(FakeStripe::session('open', [
            'id' => 'cs_2',
        ]));
        $this->webhook('payment_intent.canceled', FakeStripe::intent('canceled'));
        $statuses = [$this->reload($payment)->getStatus()];

        $this->webhook('checkout.session.expired', FakeStripe::session('expired'));
        $statuses[] = $this->reload($payment)->getStatus();

        $this->assertSame([PaymentStatus::Pending, PaymentStatus::Pending], $statuses);
    }

    public function testShouldNotReuseTheIdempotencyKeyOfAnExpiredPage(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->stripe->willAnswer(FakeStripe::session('open', [
            'id' => 'cs_2',
        ]));

        $this->gateway()->execute(CaptureCommand::forToken($token, idempotencyKey: 'key-1'));

        $this->assertContains('Idempotency-Key: key-1-cs_1', $this->stripe->sent[2]['headers']);
    }

    public function testShouldWaitForABankThatHasNotPaidYet(): void
    {
        [$payment, $token] = $this->startedPayment();
        $processing = FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('processing'),
        ]);
        $this->stripe->willAnswer($processing);

        $this->assertRedirectsTo((string) $token->getAfterUrl(), $this->visit($token->getTargetUrl() . '&stripe_checkout=completed'));
        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());

        // Starting again does not make the customer pay twice.
        $this->stripe->willAnswer($processing);
        $this->visit($token->getTargetUrl());
        $this->assertCount(3, $this->stripe->sent);

        $this->stripe->willAnswer($this->paidSession());
        $this->webhook('checkout.session.async_payment_succeeded', $this->paidSession());
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldLetTheCustomerTryAgainAfterTheBankDeclined(): void
    {
        [$payment, $token] = $this->startedPayment();
        $failed = FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('requires_payment_method', [
                'last_payment_error' => [
                    'code' => 'payment_method_provider_decline',
                    'decline_code' => 'insufficient_funds',
                    'message' => 'Not enough money.',
                ],
            ]),
        ]);

        $this->stripe->willAnswer($failed);
        $this->webhook('checkout.session.async_payment_failed', $failed);
        $this->assertSame(PaymentStatus::Failed, $this->reload($payment)->getStatus());

        $this->stripe->willAnswer($failed);
        $returned = $this->build($token->getTargetUrl() . '&stripe_checkout=completed')->getGateway('stripe');
        $result = $returned->execute(CaptureCommand::forToken($token));
        $this->assertSame(FailureReason::InsufficientFunds, $result->failure?->reason);

        $this->stripe->willAnswer($failed);
        $this->stripe->willAnswer(FakeStripe::session('open', [
            'id' => 'cs_2',
        ]));
        $this->assertRedirectsTo(self::PAGE, $this->visit($token->getTargetUrl()));
        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());
    }

    public function testShouldRecordAPaymentStripeReportsBeforeTheCustomerReturns(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->paidSession());

        $response = $this->webhook('checkout.session.completed', $this->paidSession());

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());

        $this->stripe->willAnswer($this->paidSession());
        $this->assertRedirectsTo((string) $token->getAfterUrl(), $this->visit($token->getTargetUrl() . '&stripe_checkout=completed'));
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
        $this->assertCount(3, $this->stripe->sent);
    }

    public function testShouldRecordAPaymentFromTheEventOfItsPaymentIntent(): void
    {
        [$payment] = $this->startedPayment();
        $this->stripe->willAnswer($this->paidSession());
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $this->webhook('payment_intent.succeeded', FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldKeepAPaymentPendingWhileTheCustomerTriesAnotherCard(): void
    {
        [$payment] = $this->startedPayment();
        $declined = FakeStripe::intent('requires_payment_method');
        $this->stripe->willAnswer(FakeStripe::session('open', [
            'payment_intent' => $declined,
        ]));
        $this->stripe->willAnswer($declined);

        $this->webhook('payment_intent.payment_failed', $declined);

        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());
    }

    public function testShouldRecordAnExpiredPage(): void
    {
        [$payment] = $this->startedPayment();
        $this->stripe->willAnswer(FakeStripe::session('expired', [
            'payment_intent' => FakeStripe::intent('canceled'),
        ]));

        $this->webhook('checkout.session.expired', FakeStripe::session('expired'));

        $payment = $this->reload($payment);
        $this->assertSame(PaymentStatus::Expired, $payment->getStatus());

        $this->gateway()->execute($status = new GetHumanStatus($payment));
        $this->assertTrue($status->isExpired());
    }

    public function testShouldIgnoreASessionPayumDidNotOpen(): void
    {
        $response = $this->webhook('checkout.session.completed', $this->paidSession(), null);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([], $this->stripe->sent);
    }

    public function testShouldAskForASessionAgainWhenItsPaymentIsNotKnownYet(): void
    {
        $this->assertSame(503, $this->webhook('checkout.session.completed', $this->paidSession(), 'py_unknown')->getStatusCode());
    }

    public function testShouldRefuseAForgedEvent(): void
    {
        [$payment] = $this->startedPayment();

        $response = $this->webhook('checkout.session.completed', $this->paidSession(), secret: 'whsec_forged');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());
    }

    public function testShouldKeepARefundWhenTheCustomerOpensTheReturnUrlAgain(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer(FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('succeeded', [
                'latest_charge' => FakeStripe::charge([
                    'amount_refunded' => 1234,
                ]),
            ]),
        ]));

        $this->visit($token->getTargetUrl() . '&stripe_checkout=completed');

        $this->assertSame(PaymentStatus::Refunded, $this->reload($payment)->getStatus());
    }

    /**
     * @dataProvider provideCaptures
     */
    public function testShouldAuthorizeAndCaptureLater(?int $amount, int $sent, PaymentStatus $expected): void
    {
        $this->stripe->willAnswer(FakeStripe::session('open'));
        $payment = $this->payment();
        $token = $this->token($payment, TokenPurpose::Authorize);

        $result = $this->gateway()->execute(AuthorizeCommand::forToken($token));
        $this->assertInstanceOf(Redirect::class, $result->next);
        $this->assertSame('manual', $this->stripe->sent[0]['params']['payment_intent_data']['capture_method']);

        $this->stripe->willAnswer(FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('requires_capture'),
        ]));
        $result = $this->gateway()->execute(AuthorizeCommand::forToken($token));
        $this->assertSame(PaymentStatus::Authorized, $result->status);

        $this->stripe->willAnswer(FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('requires_capture'),
        ]));
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'amount_received' => $sent,
        ]));
        $payment = $this->reload($payment);
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, $amount, 'key-1'));

        $this->assertInstanceOf(CaptureResult::class, $result);
        $this->assertSame($expected, $result->status);
        $this->assertSame($sent, $result->capturedAmount);
        $this->assertSame('/v1/payment_intents/pi_1/capture', $this->stripe->sent[3]['path']);
        $this->assertSame($sent, $this->stripe->sent[3]['params']['amount_to_capture']);
        $this->assertContains('Idempotency-Key: key-1', $this->stripe->sent[3]['headers']);
    }

    /**
     * @return iterable<string, array{int|null, int, PaymentStatus}>
     */
    public static function provideCaptures(): iterable
    {
        yield 'all of it' => [null, 1234, PaymentStatus::Captured];
        yield 'part of it' => [500, 500, PaymentStatus::PartiallyCaptured];
    }

    public function testShouldNotMoveACapturedPaymentBackWhenItsAuthorizeUrlIsOpenedAgain(): void
    {
        $payment = $this->payment($this->sessionDetails('complete'));
        $this->stripe->willAnswer($this->paidSession());

        $result = $this->gateway()->execute(AuthorizeCommand::forToken($this->token($payment, TokenPurpose::Authorize)));

        $this->assertSame(PaymentStatus::Captured, $result->status);
    }

    public function testShouldReportACaptureStripeRefuses(): void
    {
        $payment = $this->payment($this->sessionDetails('complete'));
        $this->stripe->willAnswer(FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('requires_capture'),
        ]));
        $this->stripe->willAnswer($this->invalidRequest('amount_too_large'), 400);

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, 9999));

        $this->assertSame('amount_too_large', $result->failure?->code);
        $this->assertNull($result->status);
    }

    public function testShouldSaveTheMethodOfAPayment(): void
    {
        $payment = $this->paymentWithMethod(null);
        $token = $this->token($payment);
        $this->stripe->willAnswer([
            'id' => 'cus_1',
            'object' => 'customer',
        ]);
        $this->stripe->willAnswer(FakeStripe::session('open'));
        $this->visit($token->getTargetUrl());

        $this->assertSame('cus_1', $this->stripe->sent[1]['params']['customer']);
        $this->assertSame('off_session', $this->stripe->sent[1]['params']['payment_intent_data']['setup_future_usage']);

        $paid = $this->paidSession([
            'setup_future_usage' => 'off_session',
            'latest_charge' => FakeStripe::charge([
                'customer' => 'cus_1',
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                    ],
                ],
            ]),
        ]);
        $this->stripe->willAnswer($paid);
        $this->webhook('checkout.session.completed', $paid);

        $method = $this->reload($payment)->getStoredPaymentMethod();
        $this->assertSame('pm_1', $method?->getReference());
        $this->assertSame('4242', $method->getLast4());
        $this->assertSame('cus_1', $method->getCustomer()?->getGatewayCustomerId('stripe'));

        // The method now has a reference, and the customer coming back must not be charged on it.
        $this->stripe->willAnswer($paid);
        $this->visit($token->getTargetUrl() . '&stripe_checkout=completed');
        $this->assertSame('GET', strtoupper($this->stripe->sent[3]['method']));
        $this->assertCount(4, $this->stripe->sent);
    }

    public function testShouldNotSaveAMethodForNobody(): void
    {
        $payment = $this->payment();
        $payment->setStoredPaymentMethod(new StoredPaymentMethod());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Set the customer of the payment first.');

        $this->gateway()->execute(CaptureCommand::forToken($this->token($payment)));
    }

    public function testShouldChargeAStoredMethodWithoutTheCustomer(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($this->paymentWithMethod('pm_1')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('/v1/payment_intents', $this->stripe->sent[0]['path']);
        $this->assertSame('pm_1', $this->stripe->sent[0]['params']['payment_method']);
        $this->assertSame('true', $this->stripe->sent[1]['params']['off_session']);
    }

    public function testShouldRetryADeclinedChargeOnAStoredMethod(): void
    {
        $payment = $this->paymentWithMethod('pm_1');
        $this->stripe->willDecline('card_declined', 'insufficient_funds');
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment));
        $this->assertSame(FailureReason::InsufficientFunds, $result->failure?->reason);

        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));
        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);

        // It is paid now, so asking once more only reads it.
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));
        $this->gateway()->execute(CaptureCommand::forPayment($payment));
        $this->assertSame('/v1/payment_intents/pi_1', $this->stripe->sent[2]['path']);
    }

    public function testShouldNotChargeAStoredMethodAgainWhenTheAnswerWasLost(): void
    {
        $payment = $this->paymentWithMethod('pm_1');
        $this->stripe->willStart()->willHangUp();

        try {
            $this->gateway()->execute(CaptureCommand::forPayment($payment));
            $this->fail('The connection was lost.');
        } catch (ApiConnectionException) {
        }

        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
        $this->assertCount(3, $this->stripe->sent);
        $this->assertSame('get', $this->stripe->sent[2]['method']);
    }

    public function testShouldConfirmTheSameIntentWhenTheLostRequestNeverReachedStripe(): void
    {
        $payment = $this->paymentWithMethod('pm_1');
        $this->stripe->willStart()->willHangUp();

        try {
            $this->gateway()->execute(CaptureCommand::forPayment($payment));
            $this->fail('The connection was lost.');
        } catch (ApiConnectionException) {
        }

        $this->stripe->willStart()->willCharge(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
        $this->assertSame('/v1/payment_intents/pi_1/confirm', $this->stripe->sent[4]['path']);
    }

    public function testShouldNotCallAPaymentPaidWhenItsTotalWasRaisedWhileThePageWasOpen(): void
    {
        [$payment, $token] = $this->startedPayment();
        $payment = $this->reload($payment);
        $payment->setTotalAmount(5000);
        $this->payum->getStorage(Payment::class)->update($payment);

        $this->stripe->willAnswer($this->paidSession());
        $this->visit($token->getTargetUrl() . '&stripe_checkout=completed');

        $this->assertSame(PaymentStatus::PartiallyCaptured, $this->reload($payment)->getStatus());
    }

    public function testShouldLeaveAnOpenPagePendingWhenAnotherStripeGatewayHearsOfADeclinedCard(): void
    {
        [$payment] = $this->startedPayment();
        $declined = FakeStripe::intent('requires_payment_method', [
            'last_payment_error' => [
                'code' => 'card_declined',
            ],
        ]);
        $this->stripe->willAnswer($declined);

        $this->assertSame(204, $this->webhook('payment_intent.payment_failed', $declined, gateway: 'stripe_js')->getStatusCode());
        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());
    }

    public function testShouldSendTheCustomerToTheirBankForAStoredMethod(): void
    {
        $payment = $this->paymentWithMethod('pm_1');
        $token = $this->token($payment);
        $this->stripe->willCharge(FakeStripe::intent('requires_action', [
            'next_action' => [
                'type' => 'redirect_to_url',
                'redirect_to_url' => [
                    'url' => 'https://hooks.stripe.com/3ds',
                ],
            ],
        ]));

        $this->assertRedirectsTo('https://hooks.stripe.com/3ds', $this->visit($token->getTargetUrl()));
        $this->assertSame($token->getTargetUrl(), $this->stripe->sent[1]['params']['return_url']);

        // The customer failed the check: say so, and charge again only when they ask to.
        $failed = FakeStripe::intent('requires_payment_method', [
            'last_payment_error' => [
                'code' => 'payment_intent_authentication_failure',
                'message' => 'Not authenticated.',
            ],
        ]);
        $this->stripe->willAnswer($failed);
        $returned = $this->build($token->getTargetUrl() . '&payment_intent=pi_1&redirect_status=succeeded')->getGateway('stripe');
        $result = $returned->execute(CaptureCommand::forToken($token));
        $this->assertSame(FailureReason::AuthenticationRequired, $result->failure?->reason);

        $this->stripe->willAnswer($failed);
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));
        $this->visit($token->getTargetUrl());
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldExpireThePageBeforeChargingAStoredMethod(): void
    {
        $payment = $this->paymentWithMethod('pm_1');
        $payment->setDetails($this->sessionDetails('open'));
        $this->stripe->willAnswer(FakeStripe::session('open'));
        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, initiator: Initiator::Merchant));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('/v1/checkout/sessions/cs_1/expire', $this->stripe->sent[1]['path']);
        $this->assertArrayNotHasKey(StripeState::SESSION, $payment->getDetails());
    }

    public function testShouldCancelAPaymentTheCustomerHasNotMade(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer(FakeStripe::session('expired'));

        $payment = $this->reload($payment);
        $result = $this->gateway()->execute(CancelCommand::forPayment($payment));
        $this->payum->getStorage(Payment::class)->update($payment);

        $this->assertSame(PaymentStatus::Canceled, $result->status);
        $this->assertSame('/v1/checkout/sessions/cs_1/expire', $this->stripe->sent[1]['path']);

        // The customer still has the link, and must not be able to pay with it.
        $this->stripe->willAnswer(FakeStripe::session('expired'));
        $this->assertRedirectsTo((string) $token->getAfterUrl(), $this->visit($token->getTargetUrl()));
        $this->assertSame(PaymentStatus::Canceled, $this->reload($payment)->getStatus());
    }

    public function testShouldCancelAnAuthorizationMadeJustBefore(): void
    {
        $payment = $this->payment($this->sessionDetails('open'));
        $this->stripe->willAnswer($this->invalidRequest(), 400);
        $this->stripe->willAnswer(FakeStripe::session('complete', [
            'payment_intent' => FakeStripe::intent('requires_capture'),
        ]));
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));

        $this->assertSame(PaymentStatus::Canceled, $this->gateway()->execute(CancelCommand::forPayment($payment))->status);
        $this->assertSame('/v1/payment_intents/pi_1/cancel', $this->stripe->sent[2]['path']);
        $this->assertSame(PaymentStatus::Canceled, StripeState::status(new ArrayObject($payment->getDetails())));
    }

    /**
     * @dataProvider provideSessions
     *
     * @param array<string, mixed> $overrides
     */
    public function testShouldSyncAPaymentThatOnlyHasASession(string $status, array $overrides, PaymentStatus $expected): void
    {
        $payment = $this->payment($this->sessionDetails('open'));
        $this->stripe->willAnswer(FakeStripe::session($status, $overrides));

        $this->assertSame($expected, $this->gateway()->execute(SyncCommand::forPayment($payment))->status);
        $this->assertSame($expected, StripeState::status(new ArrayObject($payment->getDetails())));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, PaymentStatus}>
     */
    public static function provideSessions(): iterable
    {
        yield 'open' => ['open', [], PaymentStatus::Pending];
        yield 'expired' => ['expired', [], PaymentStatus::Expired];
        yield 'paid' => ['complete', [
            'payment_status' => 'paid',
            'payment_intent' => FakeStripe::intent('succeeded'),
        ], PaymentStatus::Captured];
        yield 'authorized' => ['complete', [
            'payment_intent' => FakeStripe::intent('requires_capture'),
        ], PaymentStatus::Authorized];
        yield 'waiting for the bank' => ['complete', [
            'payment_intent' => FakeStripe::intent('processing'),
        ], PaymentStatus::Pending];
        yield 'declined by the bank' => ['complete', [
            'payment_intent' => FakeStripe::intent('requires_payment_method'),
        ], PaymentStatus::Failed];
        yield 'nothing to pay' => ['complete', [
            'payment_status' => 'no_payment_required',
        ], PaymentStatus::Captured];
    }

    public function testShouldRefundAPaymentMadeOnThePage(): void
    {
        [$payment, $token] = $this->startedPayment();
        $this->stripe->willAnswer($this->paidSession());
        $this->visit($token->getTargetUrl() . '&stripe_checkout=completed');

        $this->stripe->willAnswer([
            'id' => 're_1',
            'object' => 'refund',
            'status' => 'succeeded',
            'amount' => 1234,
        ]);
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'amount_refunded' => 1234,
            ]),
        ]));

        $result = $this->gateway()->execute(RefundCommand::forPayment($this->reload($payment)));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
        $this->assertSame('pi_1', $this->stripe->sent[2]['params']['payment_intent']);
    }

    /**
     * @dataProvider provideHowTheSetupIsLearnedOf
     */
    public function testShouldSaveAMethodWithoutAPayment(string $how): void
    {
        $method = $this->method(null, 'cus_1');
        $token = $this->payum->getTokenIssuer()->create(TokenPurpose::SavePaymentMethod, 'stripe', $method, 'done.php');
        $this->stripe->willAnswer($this->setupSession('open'));

        $this->assertRedirectsTo(self::PAGE, $this->build($token->getTargetUrl())->savePaymentMethod(Request::create($token->getTargetUrl())));
        $params = $this->stripe->sent[0]['params'];
        $this->assertSame('setup', $params['mode']);
        $this->assertSame('cus_1', $params['customer']);
        $this->assertSame(['card'], $params['allowed_payment_method_types']);
        $this->assertArrayNotHasKey('line_items', $params);

        $complete = $this->setupSession('complete', [
            'customer' => 'cus_1',
            'setup_intent' => [
                'id' => 'seti_1',
                'object' => 'setup_intent',
                'status' => 'succeeded',
                'client_secret' => 'seti_1_secret_x',
                'payment_method' => [
                    'id' => 'pm_9',
                    'object' => 'payment_method',
                    'card' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                        'exp_month' => 12,
                        'exp_year' => 2030,
                    ],
                ],
            ],
        ]);
        $this->stripe->willAnswer($complete);

        if ('webhook' === $how) {
            $this->assertSame(204, $this->webhook('checkout.session.completed', $complete)->getStatusCode());
        } else {
            $url = $token->getTargetUrl() . '&stripe_checkout=completed';
            $this->assertRedirectsTo((string) $token->getAfterUrl(), $this->build($url)->savePaymentMethod(Request::create($url)));
        }

        $saved = $this->build(self::SHOP)->getStorage(StoredPaymentMethod::class)->find($token->getDetails());
        $this->assertInstanceOf(StoredPaymentMethod::class, $saved);
        $this->assertSame('pm_9', $saved->getReference());
        $this->assertSame('4242', $saved->getLast4());
        $this->assertStringNotContainsString('secret', (string) json_encode($saved->getDetails()));

        // A repeated event does not bring back a method that was revoked since.
        $saved->apply(StoredPaymentMethodDetails::revoked());
        $this->payum->getStorage(StoredPaymentMethod::class)->update($saved);
        $this->webhook('checkout.session.completed', $complete);
        $this->assertCount(2, $this->stripe->sent);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHowTheSetupIsLearnedOf(): iterable
    {
        yield 'the customer comes back' => ['return'];
        yield 'webhook' => ['webhook'];
    }

    public function testShouldReportACustomerWhoSavedNothing(): void
    {
        $method = $this->method(null, 'cus_1');
        $token = $this->payum->getTokenIssuer()->create(TokenPurpose::SavePaymentMethod, 'stripe', $method, 'done.php');
        $this->stripe->willAnswer($this->setupSession('open'));
        $this->gateway()->execute(SavePaymentMethodCommand::forToken($token));

        $this->stripe->willAnswer($this->setupSession('open'));
        $this->stripe->willAnswer($this->setupSession('expired'));
        $left = $this->build($token->getTargetUrl() . '&stripe_checkout=left')->getGateway('stripe');
        $result = $left->execute(SavePaymentMethodCommand::forToken($token));

        $this->assertSame('expired', $result->failure?->code);
        $this->assertNull($result->storedPaymentMethod());

        $this->stripe->willAnswer($this->setupSession('expired'));
        $this->stripe->willAnswer($this->setupSession('open'));
        $this->assertInstanceOf(Redirect::class, $this->gateway()->execute(SavePaymentMethodCommand::forToken($token))->next);
    }

    public function testShouldNotChargeA1xPaymentAgain(): void
    {
        $payment = $this->payment(FakeStripe::charge());
        $token = $this->token($payment);

        $this->assertRedirectsTo((string) $token->getAfterUrl(), $this->visit($token->getTargetUrl()));
        $this->assertSame([], $this->stripe->sent);
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldLetA1xPaymentThatWasDeclinedBeTriedAgain(): void
    {
        $payment = $this->payment([
            'amount' => 1234,
            'currency' => 'EUR',
            'error' => [
                'message' => 'Your card was declined.',
            ],
        ]);
        $this->stripe->willAnswer(FakeStripe::session('open'));

        $this->assertRedirectsTo(self::PAGE, $this->visit($this->token($payment)->getTargetUrl()));
        $this->assertSame(PaymentStatus::Pending, StripeState::status(new ArrayObject($this->reload($payment)->getDetails())));
    }

    public function testShouldAnswerA1xCaptureRequest(): void
    {
        $this->stripe->willAnswer(FakeStripe::session('open'));

        $payment = $this->payment();
        $reply = $this->gateway()->execute(new Capture($this->token($payment)), true);

        $this->assertInstanceOf(HttpRedirect::class, $reply);
        $this->assertSame(self::PAGE, $reply->getUrl());

        $this->gateway()->execute($status = new GetHumanStatus($this->reload($payment)));
        $this->assertTrue($status->isPending());
    }

    /**
     * One request of the customer or of Stripe, handled by a Payum of its own.
     *
     * @return Payum<object>
     */
    private function build(string $url): Payum
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (new PayumBuilder())
            ->addDefaultStorages()
            ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
            ->setReferenceIndex($this->references)
            ->addGlobalService(ServerRequestInterface::class, (new ServerRequest('GET', $url))->withQueryParams($query))
            ->registerGateway('stripe', new StripeCheckoutConfig('pk_test_1', 'sk_test_1', 'whsec_1'))
            ->registerGateway('stripe_js', new StripeJsConfig('pk_test_1', 'sk_test_1', 'whsec_1'))
            ->getPayum();
    }

    private function visit(string $url): Response
    {
        return $this->build($url)->capture(Request::create($url));
    }

    /**
     * @param array<string, mixed> $object
     */
    private function webhook(string $type, array $object, ?string $reference = '', string $secret = 'whsec_1', string $gateway = 'stripe'): Response
    {
        // What was sent as metadata with the session last opened.
        if ('' === $reference) {
            $reference = array_column(array_column($this->stripe->sent, 'params'), 'metadata')[0]['payum_reference'] ?? null;
        }

        // Events name the objects they do not carry by id.
        foreach (['payment_intent', 'setup_intent'] as $key) {
            $object[$key] = $object[$key]['id'] ?? null;
        }

        $body = json_encode([
            'id' => uniqid('evt_', true),
            'object' => 'event',
            'type' => $type,
            'data' => [
                'object' => [
                    'metadata' => null === $reference ? [] : [
                        'payum_reference' => $reference,
                    ],
                ] + $object,
            ],
        ], JSON_THROW_ON_ERROR);
        $time = time();

        return $this->build('https://shop.example.com/webhooks/stripe')->webhook($gateway, Request::create(
            'https://shop.example.com/webhooks/stripe',
            'POST',
            server: [
                'HTTP_STRIPE_SIGNATURE' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret),
            ],
            content: $body,
        ));
    }

    /**
     * @return array{Payment, TokenInterface}
     */
    private function startedPayment(): array
    {
        $payment = $this->payment();
        $token = $this->token($payment);
        $this->stripe->willAnswer(FakeStripe::session('open'));
        $this->visit($token->getTargetUrl());

        return [$payment, $token];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function session(string $status, TokenInterface $token, array $overrides = []): array
    {
        return FakeStripe::session($status, $overrides + [
            'success_url' => $token->getTargetUrl() . '&stripe_checkout=completed',
        ]);
    }

    /**
     * @param array<string, mixed> $intent
     *
     * @return array<string, mixed>
     */
    private function paidSession(array $intent = []): array
    {
        return FakeStripe::session('complete', [
            'payment_status' => 'paid',
            'payment_intent' => FakeStripe::intent('succeeded', $intent),
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function setupSession(string $status, array $overrides = []): array
    {
        return FakeStripe::session($status, $overrides + [
            'mode' => 'setup',
            'payment_status' => 'no_payment_required',
            'amount_total' => null,
            'currency' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionDetails(string $status): array
    {
        return [
            StripeState::SESSION => [
                'id' => 'cs_1',
                'status' => $status,
                'payment_status' => 'unpaid',
                'canceled_by' => null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invalidRequest(string $code = 'resource_missing'): array
    {
        return [
            'error' => [
                'type' => 'invalid_request_error',
                'code' => $code,
                'message' => 'Refused.',
            ],
        ];
    }

    private function gateway(): Gateway
    {
        $this->payum = $this->build(self::SHOP);
        $gateway = $this->payum->getGateway('stripe');
        $this->assertInstanceOf(Gateway::class, $gateway);

        return $gateway;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function payment(array $details = []): Payment
    {
        $payment = new Payment();
        $payment->setNumber(uniqid('checkout-', true));
        $payment->setTotalAmount(1234);
        $payment->setCurrencyCode('EUR');
        $payment->setDetails($details);
        $this->payum->getStorage(Payment::class)->update($payment);

        return $payment;
    }

    private function customer(?string $stripeId): Customer
    {
        $customer = new Customer();
        $customer->setCustomerId(uniqid('customer-', true));

        if (null !== $stripeId) {
            $customer->setGatewayCustomerId('stripe', $stripeId);
        }

        $this->payum->getStorage(Customer::class)->update($customer);

        return $customer;
    }

    private function method(?string $reference, ?string $customerId): StoredPaymentMethod
    {
        $method = new StoredPaymentMethod();
        $method->setGatewayName('stripe');
        $method->setCustomer($this->customer($customerId));

        if (null !== $reference) {
            $method->apply(StoredPaymentMethodDetails::active($reference));
        }

        $this->payum->getStorage(StoredPaymentMethod::class)->update($method);

        return $method;
    }

    private function paymentWithMethod(?string $reference): Payment
    {
        $method = $this->method($reference, null === $reference ? null : 'cus_1');
        $payment = $this->payment();
        $payment->setCustomer($method->getCustomer());
        $payment->setStoredPaymentMethod($method);
        $this->payum->getStorage(Payment::class)->update($payment);

        return $payment;
    }

    private function token(Payment $payment, TokenPurpose $purpose = TokenPurpose::Capture): TokenInterface
    {
        $this->payum->getStorage(Payment::class)->update($payment);

        return $this->payum->getTokenIssuer()->create($purpose, 'stripe', $payment, 'done.php');
    }

    private function reload(Payment $payment): Payment
    {
        // A file storage hands out the objects it has seen, so what another request saved needs a new one.
        $this->payum = $this->build(self::SHOP);
        $found = $this->payum->getStorage(Payment::class)->find($payment->getNumber());
        $this->assertInstanceOf(Payment::class, $found);

        return $found;
    }

    private function assertRedirectsTo(string $url, Response $response): void
    {
        $this->assertTrue($response->isRedirection());
        $this->assertSame($url, $response->headers->get('Location'));
    }
}
