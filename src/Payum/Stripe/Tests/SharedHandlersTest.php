<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use ArrayObject;
use Nyholm\Psr7\ServerRequest;
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\Initiator;
use Payum\Core\Command\NotifyCommand;
use Payum\Core\Command\RefundCommand;
use Payum\Core\Command\SyncCommand;
use Payum\Core\Exception\WebhookNotVerifiedException;
use Payum\Core\Gateway;
use Payum\Core\Handler\Context;
use Payum\Core\Model\Customer;
use Payum\Core\Model\Payment;
use Payum\Core\Model\PaymentMethodType;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Reference\MerchantReference;
use Payum\Core\Request\GetHumanStatus;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction;
use Payum\Core\Result\NextAction\Challenge;
use Payum\Core\Result\NextAction\Redirect;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Result;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Security\TokenPurpose;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Stripe\Handler\NotifyHandler;
use Payum\Stripe\Request\Api\CreatePlan;
use Payum\Stripe\StripeApi;
use Payum\Stripe\StripePayments;
use Payum\Stripe\StripeState;
use Payum\Stripe\Tests\Fixture\FakeStripe;
use Payum\Stripe\Tests\Fixture\PlainStripeConfig;
use Payum\Stripe\Tests\Fixture\PlainStripeGateway;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Stripe\Util\ApiVersion;
use function array_map;
use function array_values;
use function hash_hmac;
use function json_encode;
use function preg_grep;
use function sys_get_temp_dir;
use function time;
use function uniqid;

final class SharedHandlersTest extends TestCase
{
    private FakeStripe $stripe;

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
        $this->payum = (new PayumBuilder())
            ->addDefaultStorages()
            ->addStorage(Payment::class, new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number'))
            ->registerGateway('stripe', new PlainStripeConfig('pk_test_1', 'sk_test_1', 'whsec_1'))
            ->getPayum();
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        $_SERVER = $this->server;
    }

    public function testShouldRefundTheRestOfAPayment(): void
    {
        $this->stripe->willAnswer($this->refund('succeeded', 1234));
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'amount_refunded' => 1234,
            ]),
        ]));

        $payment = $this->capturedPayment();
        $result = $this->gateway()->execute(RefundCommand::forPayment($payment, idempotencyKey: 'key-1'));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
        $this->assertSame('re_1', $result->transactionId);
        $this->assertSame([
            'payment_intent' => 'pi_1',
        ], $this->stripe->sent[0]['params']);
        $this->assertContains('Idempotency-Key: key-1', $this->stripe->sent[0]['headers']);
    }

    public function testShouldRefundPartOfAPayment(): void
    {
        $this->stripe->willAnswer($this->refund('succeeded', 200));
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'amount_refunded' => 200,
            ]),
        ]));

        $result = $this->gateway()->execute(RefundCommand::forPayment($this->capturedPayment(), 200));

        $this->assertSame(PaymentStatus::PartiallyRefunded, $result->status);
        $this->assertSame(200, $this->stripe->sent[0]['params']['amount']);
    }

    public function testShouldLeaveThePaymentAloneWhileARefundIsPending(): void
    {
        $this->stripe->willAnswer($this->refund('pending', 1234));

        $result = $this->gateway()->execute(RefundCommand::forPayment($this->capturedPayment()));

        $this->assertTrue($result->isAccepted());
        $this->assertNull($result->status);
    }

    public function testShouldReportARefundStripeRefuses(): void
    {
        $this->stripe->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'charge_already_refunded',
                'message' => 'Already refunded.',
            ],
        ], 400);

        $result = $this->gateway()->execute(RefundCommand::forPayment($this->capturedPayment()));

        $this->assertSame('charge_already_refunded', $result->failure?->code);
        $this->assertNull($result->status);
    }

    public function testShouldThrowWhenTheCredentialsAreWrong(): void
    {
        $this->stripe->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'Invalid API Key provided.',
            ],
        ], 401);

        $this->expectException(AuthenticationException::class);

        $this->gateway()->execute(RefundCommand::forPayment($this->capturedPayment()));
    }

    public function testShouldRefundAChargeA1xGatewayMade(): void
    {
        $this->stripe->willAnswer($this->refund('succeeded', 1234));
        $this->stripe->willAnswer(FakeStripe::charge([
            'refunded' => true,
            'amount_refunded' => 1234,
        ]));

        $payment = $this->payment(FakeStripe::charge());
        $result = $this->gateway()->execute(RefundCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
        $this->assertSame([
            'charge' => 'ch_1',
        ], $this->stripe->sent[0]['params']);
        $this->assertTrue($payment->getDetails()['refunded']);
    }

    public function testShouldCancelAnAuthorization(): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));

        $payment = $this->payment($this->intentDetails('requires_capture'));
        $result = $this->gateway()->execute(CancelCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Canceled, $result->status);
        $this->assertSame('/v1/payment_intents/pi_1/cancel', $this->stripe->sent[0]['path']);
    }

    /**
     * @dataProvider provideIntents
     *
     * @param array<string, mixed> $overrides
     */
    public function testShouldSyncTheStatusOfAnIntent(string $status, array $overrides, PaymentStatus $expected): void
    {
        $this->stripe->willAnswer(FakeStripe::intent($status, $overrides));

        $payment = $this->payment($this->intentDetails('processing'));
        $result = $this->gateway()->execute(SyncCommand::forPayment($payment));

        $this->assertSame($expected, $result->status);
        $this->assertSame($expected, $payment->getStatus());
        $this->assertStringNotContainsString('secret', (string) json_encode($payment->getDetails()));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, PaymentStatus}>
     */
    public static function provideIntents(): iterable
    {
        yield 'no payment method yet' => ['requires_payment_method', [], PaymentStatus::Pending];
        yield 'waiting for the customer' => ['requires_action', [], PaymentStatus::Pending];
        yield 'processing' => ['processing', [], PaymentStatus::Pending];
        yield 'authorized' => ['requires_capture', [], PaymentStatus::Authorized];
        yield 'canceled' => ['canceled', [], PaymentStatus::Canceled];
        yield 'captured' => ['succeeded', [], PaymentStatus::Captured];
        yield 'partly captured' => ['succeeded', [
            'amount_received' => 1000,
        ], PaymentStatus::PartiallyCaptured];
        yield 'disputed' => ['succeeded', [
            'latest_charge' => FakeStripe::charge([
                'disputed' => true,
            ]),
        ], PaymentStatus::Disputed];
        yield 'unheard of' => ['something_new', [], PaymentStatus::Unknown];
    }

    /**
     * @dataProvider provideDisputes
     */
    public function testShouldRecordHowADisputeEnded(string $dispute, PaymentStatus $expected): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'disputed' => true,
            ]),
        ]));

        $payment = $this->capturedPayment();
        $result = $this->notify($payment, 'charge.dispute.closed', [
            'id' => 'dp_1',
            'object' => 'dispute',
            'payment_intent' => 'pi_1',
            'status' => $dispute,
        ]);

        $this->assertSame($expected, $result->status);
        $this->assertSame($expected, $this->reload($payment)->getStatus());
    }

    /**
     * @return iterable<string, array{string, PaymentStatus}>
     */
    public static function provideDisputes(): iterable
    {
        yield 'lost' => ['lost', PaymentStatus::ChargedBack];
        yield 'won' => ['won', PaymentStatus::Captured];
    }

    public function testShouldReadThePaymentAgainWhenNotified(): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $payment = $this->payment($this->intentDetails('processing'));
        $this->payum->getStorage(Payment::class)->update($payment);
        $result = $this->notify($payment, 'payment_intent.succeeded', FakeStripe::intent('processing'));

        $this->assertSame('pi_1', $result->transactionId);
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldMeasureAPartialChargeAgainstTheWholePaymentWhenTheWebhookComesFirst(): void
    {
        $payment = $this->payment([]);
        $storage = $this->payum->getStorage(Payment::class);
        $storage->update($payment);
        $partial = FakeStripe::intent('succeeded', [
            'amount' => 500,
            'amount_received' => 500,
            'metadata' => [
                NotifyHandler::MERCHANT_REFERENCE => MerchantReference::of($storage->identify($payment)),
            ],
        ]);
        $this->stripe->willAnswer($partial)->willAnswer($partial);

        $this->notify($payment, 'payment_intent.succeeded', $partial);

        $payment = $this->reload($payment);
        $this->assertSame(PaymentStatus::PartiallyCaptured, $payment->getStatus());

        $result = $this->gateway()->execute(SyncCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $result->status);
    }

    public function testShouldIgnoreAnEventAboutAnotherPayment(): void
    {
        $result = $this->notify($this->capturedPayment(), 'payment_intent.succeeded', FakeStripe::intent('succeeded', [
            'id' => 'pi_other',
        ]));

        $this->assertNull($result->status);
        $this->assertSame([], $this->stripe->sent);
    }

    public function testShouldRefuseAnEventWithAForgedSignature(): void
    {
        $this->expectException(WebhookNotVerifiedException::class);

        $this->notify($this->capturedPayment(), 'payment_intent.succeeded', FakeStripe::intent('succeeded'), 'whsec_forged');
    }

    public function testShouldNotReportADeclineAsAFault(): void
    {
        $this->stripe->willDecline('card_declined', 'insufficient_funds');

        $result = $this->gateway()->execute(RefundCommand::forPayment($this->capturedPayment()));

        $this->assertSame(FailureReason::InsufficientFunds, $result->failure?->reason);
    }

    public function testShouldAnswerA1xStatusRequestForAPaymentMadeBeforeTheUpgrade(): void
    {
        $this->gateway()->execute($status = new GetHumanStatus($this->payment(FakeStripe::charge())));

        $this->assertTrue($status->isCaptured());
    }

    public function testShouldStillCreateAPlanOnTheAccountsOwnApiVersion(): void
    {
        $this->stripe->willAnswer([
            'id' => 'gold',
            'object' => 'plan',
        ]);

        $plan = new ArrayObject([
            'amount' => 2000,
        ]);
        $this->gateway()->execute(new CreatePlan($plan));

        $this->assertSame([
            'amount' => 2000,
            'id' => 'gold',
            'object' => 'plan',
        ], $plan->getArrayCopy());
        $this->assertContains('Stripe-Version: ', $this->stripe->sent[0]['headers']);
        $this->assertSame(ApiVersion::CURRENT, Stripe::getApiVersion());
    }

    public function testShouldNotHideAConnectionErrorBehindATypeError(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willThrowException(new ApiConnectionException('Could not connect to Stripe.'));
        ApiRequestor::setHttpClient($client);

        $this->expectException(ApiConnectionException::class);

        $this->gateway()->execute(new CreatePlan(new ArrayObject([
            'amount' => 2000,
        ])));
    }

    public function testShouldSaveTheMethodOfAFirstPayment(): void
    {
        $this->stripe->willAnswer([
            'id' => 'cus_1',
            'object' => 'customer',
        ]);
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'customer' => 'cus_1',
                'payment_method' => 'pm_new',
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                        'exp_month' => 12,
                        'exp_year' => 2030,
                    ],
                ],
            ]),
        ]));

        $payment = $this->paymentWithMethod();
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, initiator: Initiator::Customer));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('pm_new', $payment->getStoredPaymentMethod()?->getReference());
        $this->assertSame('4242', $payment->getStoredPaymentMethod()->getLast4());
        $this->assertSame('cus_1', $payment->getCustomer()?->getGatewayCustomerId('stripe'));
        $this->assertSame('off_session', $this->stripe->sent[1]['params']['setup_future_usage']);
        $this->assertSame('cus_1', $this->stripe->sent[1]['params']['customer']);
    }

    public function testShouldSaveTheMethodOfAPaymentTheCustomerNeverCameBackFrom(): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'setup_future_usage' => 'off_session',
            'latest_charge' => FakeStripe::charge([
                'customer' => 'cus_1',
                'payment_method' => 'pm_ideal',
                'payment_method_details' => [
                    'type' => 'ideal',
                    'ideal' => [
                        'generated_sepa_debit' => 'pm_sepa',
                        'iban_last4' => '3000',
                    ],
                ],
            ]),
        ]));

        $payment = $this->paymentWithMethod();
        $payment->setDetails($this->intentDetails('processing'));
        $this->payum->getStorage(Payment::class)->update($payment);
        $this->notify($payment, 'payment_intent.succeeded', FakeStripe::intent('succeeded'));

        $method = $this->reload($payment)->getStoredPaymentMethod();
        $this->assertSame('pm_sepa', $method?->getReference());
        $this->assertSame('3000', $method->getLast4());
        $this->assertSame(PaymentMethodType::BankDebit, $method->getType());
    }

    public function testShouldChargeAStoredMethodWithoutTheCustomer(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $payment = $this->paymentWithMethod('pm_1', 'cus_1');
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('pm_1', $this->stripe->sent[0]['params']['payment_method']);
        $this->assertSame('cus_1', $this->stripe->sent[0]['params']['customer']);
        $this->assertSame('true', $this->stripe->sent[1]['params']['off_session']);
        $this->assertArrayNotHasKey('setup_future_usage', $this->stripe->sent[0]['params']);
    }

    /**
     * @dataProvider provideHowThePaymentIsLearnedOf
     */
    public function testShouldSaveTheMethodOfAPaymentTheCustomerHasNotComeBackFrom(string $how): void
    {
        $this->stripe->willAnswer($intent = FakeStripe::intent('succeeded', [
            'setup_future_usage' => 'off_session',
            'latest_charge' => FakeStripe::charge([
                'customer' => 'cus_1',
            ]),
        ]));

        $payment = $this->paymentWithMethod();
        $payment->setDetails($this->intentDetails('requires_action'));
        $this->payum->getStorage(Payment::class)->update($payment);

        $result = 'webhook' === $how
            ? $this->notify($payment, 'payment_intent.succeeded', $intent)
            : $this->gateway()->execute(SyncCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('pm_1', $result->storedPaymentMethod()?->reference);
        $this->assertSame('cus_1', $result->storedPaymentMethod()->gatewayCustomerId);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHowThePaymentIsLearnedOf(): iterable
    {
        yield 'webhook' => ['webhook'];
        yield 'sync' => ['sync'];
    }

    public function testShouldNotSaveAMethodStripeDidNotKeep(): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $payment = $this->paymentWithMethod();
        $payment->setDetails($this->intentDetails('requires_action'));

        $this->assertNull($this->gateway()->execute(SyncCommand::forPayment($payment))->storedPaymentMethod());
    }

    public function testShouldSaveTheDebitMethodMadeFromAOneTimeMethod(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'payment_method' => 'pm_ideal',
                'payment_method_details' => [
                    'type' => 'ideal',
                    'ideal' => [
                        'generated_sepa_debit' => 'pm_sepa',
                    ],
                ],
            ]),
        ]));

        $payment = $this->paymentWithMethod(customerId: 'cus_1');
        $this->gateway()->execute(CaptureCommand::forPayment($payment, initiator: Initiator::Customer));

        $this->assertSame('pm_sepa', $payment->getStoredPaymentMethod()?->getReference());
    }

    public function testShouldNotReportARefundedPaymentAsCaptured(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'amount_refunded' => 1234,
            ]),
        ]));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($this->paymentWithMethod('pm_1', 'cus_1')));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
    }

    public function testShouldLetADeclinedPaymentBeTriedAgain(): void
    {
        $this->stripe->willStart()->willDecline('authentication_required', 'authentication_required');

        $payment = $this->paymentWithMethod('pm_1', 'cus_1');
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment));

        $this->assertSame(FailureReason::AuthenticationRequired, $result->failure?->reason);
        $this->assertNull($result->status);
        $this->assertSame('requires_payment_method', $payment->getDetails()[StripeState::INTENT]['status']);
    }

    /**
     * @dataProvider provideNextActions
     *
     * @param class-string<NextAction> $expected
     */
    public function testShouldSendTheCustomerAwayToAuthenticateOrApprove(string $type, string $expected): void
    {
        $this->stripe->willCharge(FakeStripe::intent('requires_action', [
            'payment_method' => [
                'id' => 'pm_1',
                'object' => 'payment_method',
                'type' => $type,
            ],
            'next_action' => [
                'type' => 'redirect_to_url',
                'redirect_to_url' => [
                    'url' => 'https://hooks.stripe.com/redirect/1',
                ],
            ],
        ]));

        $token = $this->payum->prepare('stripe', $this->paymentWithMethod('pm_1', 'cus_1'), 'done.php');
        $result = $this->gateway()->execute(CaptureCommand::forToken($token));

        $this->assertSame(PaymentStatus::Pending, $result->status);
        $this->assertInstanceOf($expected, $result->next);
        $this->assertSame($token->getTargetUrl(), $this->stripe->sent[1]['params']['return_url']);
    }

    /**
     * @return iterable<string, array{string, class-string<NextAction>}>
     */
    public static function provideNextActions(): iterable
    {
        yield 'a card runs 3-D Secure' => ['card', Challenge::class];
        yield 'another method is approved elsewhere' => ['ideal', Redirect::class];
    }

    public function testShouldNotStartAnAuthenticationTheCustomerCannotFinish(): void
    {
        $this->stripe->willStart()->willDecline('payment_intent_action_required');

        $payment = $this->paymentWithMethod('pm_1', 'cus_1', PaymentMethodType::Card);
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, initiator: Initiator::Customer));

        $this->assertSame(FailureReason::AuthenticationRequired, $result->failure?->reason);
        $this->assertSame('true', $this->stripe->sent[1]['params']['error_on_requires_action']);
        $this->assertSame(['card'], $this->stripe->sent[1]['params']['allowed_payment_method_types']);
        $this->assertArrayNotHasKey('automatic_payment_methods', $this->stripe->sent[1]['params']);
    }

    public function testShouldReportWhatBecameOfAPaymentThatWasAlreadyRefunded(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'amount_refunded' => 1234,
            ]),
        ]));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($this->paymentWithMethod('pm_1', 'cus_1')));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
    }

    public function testShouldMeasureAPartialChargeAgainstTheWholePayment(): void
    {
        $intent = PaymentIntent::constructFrom(FakeStripe::intent('succeeded', [
            'amount' => 500,
            'amount_received' => 500,
        ]));
        $state = new ArrayObject();

        StripeState::writeIntent($state, $intent, 1234);
        StripeState::writeIntent($state, $intent);

        $this->assertSame(PaymentStatus::PartiallyCaptured, StripeState::status($state));
    }

    public function testShouldKeepACapturedPaymentCapturedWhenItsTotalIsRaisedLater(): void
    {
        $intent = PaymentIntent::constructFrom(FakeStripe::intent('succeeded'));
        $state = new ArrayObject();

        StripeState::writeIntent($state, $intent, 1234);
        StripeState::writeIntent($state, $intent, 9999);

        $this->assertSame(PaymentStatus::Captured, StripeState::status($state));
    }

    public function testShouldCreateTheSameCustomerWhenAKeyIsTriedAgain(): void
    {
        $customer = [
            'id' => 'cus_1',
            'object' => 'customer',
        ];
        $outage = [
            'error' => [
                'type' => 'api_error',
                'message' => 'Something went wrong on Stripe\'s end.',
            ],
        ];
        $this->stripe->willAnswer($customer)->willAnswer($outage, 500);
        $this->stripe->willAnswer($customer)->willCharge(FakeStripe::intent('succeeded'));

        $capture = CaptureCommand::forPayment($this->paymentWithMethod(), idempotencyKey: 'key-1', initiator: Initiator::Customer);

        try {
            $this->gateway()->execute($capture);
            $this->fail('Stripe was down.');
        } catch (ApiErrorException) {
        }

        $this->gateway()->execute($capture);

        $keys = array_map(
            static fn (array $request): array => array_values(preg_grep('/^Idempotency-Key/', $request['headers']) ?: []),
            $this->stripe->sent,
        );

        $this->assertSame($keys[0], $keys[2]);
        $this->assertSame($keys[1], $keys[3]);
        $this->assertNotSame($keys[0], $keys[1]);
    }

    /**
     * @dataProvider provideResultsOfAnIntentReadAgain
     *
     * @param array<string, mixed> $charge
     */
    public function testShouldNotMoveAPaymentBackWhenItsPageIsOpenedAgain(array $charge, PaymentStatus $expected): void
    {
        $context = $this->createContext($this->capturedPayment());
        $intent = PaymentIntent::constructFrom(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge($charge),
        ]));
        $payments = new StripePayments(new StripeApi(new PlainStripeConfig('pk_test_1', 'sk_test_1')));

        $this->assertSame($expected, $payments->captureResult($context, $intent)->status);
        $this->assertSame($expected, $payments->authorizeResult($context, $intent)->status);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, PaymentStatus}>
     */
    public static function provideResultsOfAnIntentReadAgain(): iterable
    {
        yield 'captured' => [[], PaymentStatus::Captured];
        yield 'refunded' => [[
            'amount_refunded' => 1234,
        ], PaymentStatus::Refunded];
        yield 'disputed' => [[
            'disputed' => true,
        ], PaymentStatus::Disputed];
    }

    private function createContext(Payment $payment): Context
    {
        return new Context(
            $this->gateway(),
            CaptureCommand::forPayment($payment),
            new PlainStripeGateway(),
            new ServerRequest('GET', 'https://shop.example.com/'),
            $this->payum->getTokenIssuer(),
            $payment,
        );
    }

    private function paymentWithMethod(?string $reference = null, ?string $customerId = null, ?PaymentMethodType $type = null): Payment
    {
        $customer = new Customer();
        $customer->setCustomerId('42');

        if (null !== $customerId) {
            $customer->setGatewayCustomerId('stripe', $customerId);
        }

        $method = new StoredPaymentMethod();
        $method->setCustomer($customer);

        if (null !== $reference) {
            $method->apply(StoredPaymentMethodDetails::active($reference, type: $type));
        }

        $payment = $this->payment([]);
        $payment->setCustomer($customer);
        $payment->setStoredPaymentMethod($method);
        $this->payum->getStorage(Payment::class)->update($payment);

        return $payment;
    }

    private function gateway(): Gateway
    {
        $gateway = $this->payum->getGateway('stripe');
        $this->assertInstanceOf(Gateway::class, $gateway);

        return $gateway;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function payment(array $details): Payment
    {
        $payment = new Payment();
        $payment->setNumber(uniqid('payment-', true));
        $payment->setTotalAmount(1234);
        $payment->setCurrencyCode('EUR');
        $payment->setDetails($details);

        return $payment;
    }

    private function capturedPayment(): Payment
    {
        $payment = $this->payment($this->intentDetails('succeeded'));
        $this->payum->getStorage(Payment::class)->update($payment);

        return $payment;
    }

    /**
     * @return array<string, mixed>
     */
    private function intentDetails(string $status): array
    {
        $details = new ArrayObject();
        StripeState::writeIntent($details, PaymentIntent::constructFrom(FakeStripe::intent($status)));

        return $details->getArrayCopy();
    }

    private function reload(Payment $payment): Payment
    {
        $found = $this->payum->getStorage(Payment::class)->find($payment->getNumber());
        $this->assertInstanceOf(Payment::class, $found);

        return $found;
    }

    /**
     * @return array<string, mixed>
     */
    private function refund(string $status, int $amount): array
    {
        return [
            'id' => 're_1',
            'object' => 'refund',
            'status' => $status,
            'amount' => $amount,
        ];
    }

    /**
     * @param array<string, mixed> $object
     */
    private function notify(Payment $payment, string $type, array $object, string $secret = 'whsec_1'): Result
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
        $token = $this->payum->getTokenIssuer()->create(TokenPurpose::Notify, 'stripe', $payment);

        $request = new ServerRequest('POST', $token->getTargetUrl(), [
            'Stripe-Signature' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret),
        ], $body);

        return $this->gateway()->execute(NotifyCommand::forToken($token)->withEvent($this->gateway()->verifyWebhook($request)));
    }
}
