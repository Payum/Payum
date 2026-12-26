<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use ArrayObject;
use DateTime;
use Nyholm\Psr7\ServerRequest;
use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\ChargeReason;
use Payum\Core\Command\NotifyCommand;
use Payum\Core\Command\PaymentMethod\TokenizedMethod;
use Payum\Core\Command\RefundCommand;
use Payum\Core\Command\SyncCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Gateway;
use Payum\Core\Gateway\Capability;
use Payum\Core\Handler\WebhookEvent;
use Payum\Core\Model\CreditCard;
use Payum\Core\Model\Customer;
use Payum\Core\Model\Identity;
use Payum\Core\Model\Payment;
use Payum\Core\Model\PaymentMethodType;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Payum;
use Payum\Core\PayumBuilder;
use Payum\Core\Reference\MerchantReference;
use Payum\Core\Reply\HttpRedirect;
use Payum\Core\Request\Capture;
use Payum\Core\Request\GetHumanStatus;
use Payum\Core\Result\CaptureResult;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\Challenge;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Result;
use Payum\Core\Result\StoredPaymentMethodDetails;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Security\TokenPurpose;
use Payum\Core\Storage\FilesystemStorage;
use Payum\Core\Template\CardForm;
use Payum\Stripe\StripeDirectConfig;
use Payum\Stripe\StripeDirectGateway;
use Payum\Stripe\StripeState;
use Payum\Stripe\Tests\Fixture\FakeStripe;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentIntent;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use function array_column;
use function array_key_last;
use function count;
use function implode;
use function json_encode;
use function preg_grep;
use function serialize;
use function strtolower;
use function sys_get_temp_dir;
use function uniqid;

final class StripeDirectGatewayTest extends TestCase
{
    private const NUMBER = '4242424242424242';

    private const CVC = '987';

    private FakeStripe $stripe;

    /**
     * @var Payum<object>
     */
    private Payum $payum;

    /**
     * @var array<string, mixed>
     */
    private array $server;

    private bool $cardForm = false;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $_SERVER = [
            'HTTP_HOST' => 'shop.example.com',
        ];
        $this->stripe = FakeStripe::install();
        $this->payum = $this->build(new ServerRequest('GET', 'https://shop.example.com/capture.php'));
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        $_SERVER = $this->server;
    }

    public function testShouldSayWhatItIs(): void
    {
        $gateway = new StripeDirectGateway();

        $this->assertSame('Stripe Direct', $gateway->name());
        $this->assertSame(StripeDirectConfig::class, $gateway->configClass());
        $this->assertContains(Capability::ThreeDSecure, $gateway->capabilities());
    }

    public function testShouldChargeTheMethodGivenWithTheCommand(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $result = $this->gateway()->execute(CaptureCommand::forToken($token, idempotencyKey: 'key-1', paymentMethod: new TokenizedMethod('pm_card_visa')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('pi_1', $result->transactionId);
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());

        $sent = $this->stripe->sent[0];
        $this->assertSame('/v1/payment_intents', $sent['path']);
        $this->assertSame('pm_card_visa', $sent['params']['payment_method']);
        $this->assertArrayNotHasKey('confirm', $sent['params']);
        $this->assertSame('automatic', $sent['params']['capture_method']);
        $this->assertSame(1234, $sent['params']['amount']);
        $this->assertSame('eur', $sent['params']['currency']);

        $confirmed = $this->stripe->sent[1];
        $this->assertSame('/v1/payment_intents/pi_1/confirm', $confirmed['path']);
        $this->assertSame('pm_card_visa', $confirmed['params']['payment_method']);
        $this->assertSame($token->getTargetUrl(), $confirmed['params']['return_url']);
        $this->assertNotSame($this->keyOf(0), $this->keyOf(1));
    }

    public function testShouldFinishOnTheWayBackFrom3dSecure(): void
    {
        $this->stripe->willCharge($this->challenge())->willAnswer(FakeStripe::intent('succeeded'));

        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $result = $this->gateway()->execute(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertInstanceOf(Challenge::class, $result->next);
        $this->assertSame('https://hooks.stripe.com/3ds/1', $result->next->url);
        $this->assertSame(PaymentStatus::Pending, $this->reload($payment)->getStatus());

        $response = $this->payum->capture(Request::create($token->getTargetUrl() . '&payment_intent=pi_1&payment_intent_client_secret=pi_1_secret_x'));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame($token->getAfterUrl(), $response->getTargetUrl());
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
        $this->assertSame(['/v1/payment_intents', '/v1/payment_intents/pi_1/confirm', '/v1/payment_intents/pi_1'], array_column($this->stripe->sent, 'path'));
        $this->assertStringNotContainsString('secret', (string) json_encode($this->reload($payment)->getDetails()));
    }

    public function testShouldSendTheCustomerToTheSameChallengeWhenThePageIsReloaded(): void
    {
        $this->stripe->willCharge($this->challenge())->willAnswer($this->challenge());

        $command = CaptureCommand::forToken($this->payum->prepare('stripe', $this->payment(), 'done.php'), paymentMethod: new TokenizedMethod('pm_1'));
        $this->gateway()->execute($command);
        $result = $this->gateway()->execute($command);

        $this->assertInstanceOf(Challenge::class, $result->next);
        $this->assertSame(['post', 'post', 'get'], array_column($this->stripe->sent, 'method'));
    }

    /**
     * @dataProvider provideWhoSeesThePaymentFirst
     *
     * @param callable(self, Payment, TokenInterface): void $see
     */
    public function testShouldNotCallAPaymentPaidInAnotherCurrency(callable $see): void
    {
        [$payment, $token] = $this->challengedPayment();
        $payment->setCurrencyCode('USD');
        $this->storage()->update($payment);
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $see($this, $payment, $token);

        $this->assertSame(PaymentStatus::PartiallyCaptured, $this->reload($payment)->getStatus());
    }

    /**
     * @dataProvider provideWhoSeesThePaymentFirst
     *
     * @param callable(self, Payment, TokenInterface): void $see
     */
    public function testShouldMeasureAnOldChallengeAgainstTheRaisedTotal(callable $see): void
    {
        [$payment, $token] = $this->challengedPayment();
        $payment->setTotalAmount(5000);
        $this->storage()->update($payment);
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $see($this, $payment, $token);

        $this->assertSame(PaymentStatus::PartiallyCaptured, $this->reload($payment)->getStatus());
        $this->assertCount(3, $this->stripe->sent);
    }

    /**
     * @return iterable<string, array{callable(self, Payment, TokenInterface): void}>
     */
    public static function provideWhoSeesThePaymentFirst(): iterable
    {
        yield 'the customer coming back' => [static function (self $test, Payment $payment, TokenInterface $token): void {
            $test->gateway()->execute(CaptureCommand::forToken($token));
        }];
        yield 'a webhook' => [static function (self $test, Payment $payment): void {
            $token = $test->payum->getTokenIssuer()->create(TokenPurpose::Notify, 'stripe', $payment);
            $test->gateway()->execute(NotifyCommand::forToken($token)->withEvent(
                WebhookEvent::verified([], 'evt_1', 'payment_intent.succeeded', reference: 'pi_1'),
            ));
        }];
        yield 'a sync' => [static function (self $test, Payment $payment): void {
            $test->gateway()->execute(SyncCommand::forPayment($payment));
            $test->storage()->update($payment);
        }];
    }

    /**
     * @dataProvider provideChanges
     */
    public function testShouldStartOverWhenThePaymentChangesDuringAChallenge(int $total, string $currency): void
    {
        [$payment, $token] = $this->challengedPayment();
        $payment->setTotalAmount($total);
        $payment->setCurrencyCode($currency);
        $this->stripe->willAnswer($this->challenge())->willAnswer($this->challenge());
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->stripe->willCharge(FakeStripe::intent('requires_action', [
            'id' => 'pi_2',
            'amount' => $total,
        ]));

        // An update on the way records nothing that would hide the change.
        $this->gateway()->execute(SyncCommand::forPayment($payment));
        $this->storage()->update($payment);
        $this->gateway()->execute(CaptureCommand::forToken($token, idempotencyKey: 'key-1'));

        $this->assertSame('/v1/payment_intents/pi_1/cancel', $this->stripe->sent[4]['path']);
        $this->assertSame($total, $this->stripe->sent[5]['params']['amount']);
        $this->assertSame(strtolower($currency), $this->stripe->sent[5]['params']['currency']);
        $this->assertSame('pm_1', $this->stripe->sent[5]['params']['payment_method']);
        $this->assertSame('pi_2', $this->reload($payment)->getDetails()[StripeState::INTENT]['id']);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideChanges(): iterable
    {
        yield 'a raised total' => [5000, 'EUR'];
        yield 'a lowered total' => [1000, 'EUR'];
        yield 'another currency' => [1234, 'USD'];
    }

    public function testShouldNotChargeASecondTimeWhenTheCustomerFinishesDuringTheCancel(): void
    {
        [$payment, $token] = $this->challengedPayment();
        $payment->setTotalAmount(5000);
        $this->storage()->update($payment);
        $this->stripe->willAnswer($this->challenge());
        $this->stripe->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_unexpected_state',
                'message' => 'You cannot cancel this PaymentIntent because it has a status of succeeded.',
            ],
        ], 400);
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forToken($token));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $result->status);
        $this->assertCount(5, $this->stripe->sent);
    }

    public function testShouldAskForAMethodAgainWhenStripeTakesTheOldOneOnlyOnce(): void
    {
        $this->turnTheCardFormOn();
        [$payment, $token] = $this->challengedPayment();
        $payment->setTotalAmount(5000);
        $this->storage()->update($payment);
        $this->stripe->willAnswer($this->challenge())->willAnswer(FakeStripe::intent('canceled'));
        $this->stripe->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'This PaymentMethod may not be used again.',
            ],
        ], 400);

        $this->assertAsksForACard($this->gateway()->execute(CaptureCommand::forToken($token)));

        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'id' => 'pi_2',
            'amount' => 5000,
            'amount_received' => 5000,
        ]));
        $result = $this->gateway()->execute(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_2')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
    }

    /**
     * @dataProvider provideKeys
     */
    public function testShouldOnlyReadWhatHappenedWhenTheAnswerToTheConfirmationIsLost(?string $key): void
    {
        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $command = CaptureCommand::forToken($token, idempotencyKey: $key, paymentMethod: new TokenizedMethod('pm_1'));
        $this->stripe->willStart()->willHangUp();
        $this->executeInANewRequest($command, ApiConnectionException::class);
        $this->assertSame(PaymentStatus::Pending, StripeState::status(new ArrayObject($this->reload($payment)->getDetails())));

        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));
        $this->executeInANewRequest($command);

        $this->assertSame(['post', 'post', 'get'], array_column($this->stripe->sent, 'method'));
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    /**
     * @dataProvider provideKeys
     */
    public function testShouldConfirmTheSameIntentWhenTheConfirmationNeverArrived(?string $key): void
    {
        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $this->stripe->willStart()->willHangUp();
        $this->executeInANewRequest(CaptureCommand::forToken($token, idempotencyKey: $key, paymentMethod: new TokenizedMethod('pm_1')), ApiConnectionException::class);

        // The customer reloads the page, which sends no method.
        $this->stripe->willStart([
            'payment_method' => $this->paymentMethod(),
        ])->willCharge(FakeStripe::intent('succeeded'));
        $this->executeInANewRequest(CaptureCommand::forToken($token, idempotencyKey: $key));

        $this->assertSame([
            '/v1/payment_intents',
            '/v1/payment_intents/pi_1/confirm',
            '/v1/payment_intents/pi_1',
            '/v1/payment_intents/pi_1',
            '/v1/payment_intents/pi_1/confirm',
        ], array_column($this->stripe->sent, 'path'));
        $this->assertSame('pm_1', $this->stripe->sent[4]['params']['payment_method']);

        if (null !== $key) {
            $this->assertSame($this->keyOf(1), $this->keyOf(4));
        }

        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideKeys(): iterable
    {
        yield 'with a key' => ['key-1'];
        yield 'without a key' => [null];
    }

    public function testShouldStartAgainWhenTheIntentWasNeverHeardOf(): void
    {
        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $command = CaptureCommand::forToken($token, idempotencyKey: 'key-1', paymentMethod: new TokenizedMethod('pm_1'));
        $this->stripe->willHangUp();
        $this->executeInANewRequest($command, ApiConnectionException::class);
        $this->assertNull(StripeState::intentId(new ArrayObject($this->reload($payment)->getDetails())));

        $this->stripe->willCharge(FakeStripe::intent('succeeded'));
        $this->executeInANewRequest($command);

        $this->assertSame($this->stripe->sent[0]['params'], $this->stripe->sent[1]['params']);
        $this->assertSame($this->keyOf(0), $this->keyOf(1));
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldUseTheSameIntentForAnotherCardAfterADecline(): void
    {
        $this->turnTheCardFormOn();
        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $this->stripe->willStart()->willDecline('card_declined');
        $this->executeInANewRequest(CaptureCommand::forToken($token, idempotencyKey: 'key-1', paymentMethod: new TokenizedMethod('pm_1')));

        // The customer has heard of it, so the page asks for a card.
        $this->stripe->willAnswer($this->failedChallenge());
        $this->assertAsksForACard($this->gateway()->execute(CaptureCommand::forToken($token)));

        $payment = $this->reload($payment);
        $payment->setTotalAmount(5000);
        $payment->setCurrencyCode('USD');
        $this->storage()->update($payment);
        $paid = FakeStripe::intent('succeeded', [
            'amount' => 5000,
            'amount_received' => 5000,
            'currency' => 'usd',
        ]);
        $this->stripe->willAnswer($this->failedChallenge())->willCharge($paid);
        $this->executeInANewRequest(CaptureCommand::forToken($token, idempotencyKey: 'key-2', paymentMethod: new TokenizedMethod('pm_2')));

        [, , , , $updated, $confirmed] = $this->stripe->sent;
        $this->assertSame('/v1/payment_intents/pi_1', $updated['path']);
        $this->assertSame(5000, $updated['params']['amount']);
        $this->assertSame('usd', $updated['params']['currency']);
        $this->assertSame('/v1/payment_intents/pi_1/confirm', $confirmed['path']);
        $this->assertSame('pm_2', $confirmed['params']['payment_method']);
        // Under a key that was used before, Stripe would repeat the decline.
        $this->assertNotSame($this->keyOf(1), $this->keyOf(5));
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldRecoverARestartThatDidNotFinish(): void
    {
        [$payment, $token] = $this->challengedPayment();
        $payment->setTotalAmount(5000);
        $this->storage()->update($payment);
        $this->stripe->willAnswer($this->challenge())->willAnswer(FakeStripe::intent('canceled'))->willHangUp();
        $this->executeInANewRequest(CaptureCommand::forToken($token), ApiConnectionException::class);

        // Stripe reports the cancel, which was not the merchant's.
        $payment = $this->reload($payment);
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->gateway()->execute(SyncCommand::forPayment($payment));
        $this->storage()->update($payment);

        $this->stripe->willAnswer(FakeStripe::intent('canceled'))->willCharge(FakeStripe::intent('succeeded', [
            'id' => 'pi_2',
            'amount' => 5000,
            'amount_received' => 5000,
        ]));
        $this->executeInANewRequest(CaptureCommand::forToken($token));

        $this->assertSame('pm_1', $this->stripe->sent[8]['params']['payment_method']);
        $this->assertSame('/v1/payment_intents/pi_2/confirm', $this->stripe->sent[8]['path']);
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldRecoverWhenTheAnswerToTheCancelIsLost(): void
    {
        $this->turnTheCardFormOn();
        [$payment, $token] = $this->challengedPayment();
        $this->stripe->willAnswer($this->challenge())->willHangUp();
        $this->executeInANewRequest(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_2')), ApiConnectionException::class);

        // The customer gave up pm_1, so it is not charged behind their back.
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->assertAsksForACard($this->gateway()->execute(CaptureCommand::forToken($token)));

        $this->assertSame('get', $this->stripe->sent[array_key_last($this->stripe->sent)]['method']);
    }

    public function testShouldNotChargeAnotherMethodOnceTheMerchantCanceled(): void
    {
        [$payment, $token] = $this->challengedPayment();
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->gateway()->execute(CancelCommand::forPayment($payment));
        $this->storage()->update($payment);
        $sent = count($this->stripe->sent);

        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->executeInANewRequest(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_2')));

        $this->assertCount($sent + 1, $this->stripe->sent);
        $this->assertSame(PaymentStatus::Canceled, $this->reload($payment)->getStatus());
    }

    /**
     * @dataProvider provideMerchantCancels
     *
     * @param array<string, mixed> $answer
     */
    public function testShouldNotReviveAPaymentTheMerchantCanceled(array $answer, int $status): void
    {
        [$payment, $token] = $this->challengedPayment();
        $payment->setTotalAmount(5000);
        $this->storage()->update($payment);
        $this->stripe->willAnswer($this->challenge())->willAnswer(FakeStripe::intent('canceled'))->willHangUp();
        $this->executeInANewRequest(CaptureCommand::forToken($token), ApiConnectionException::class);

        $payment = $this->reload($payment);
        $this->stripe->willAnswer($answer, $status);
        $this->gateway()->execute(CancelCommand::forPayment($payment));
        $this->storage()->update($payment);

        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->executeInANewRequest(CaptureCommand::forToken($token));

        $this->assertSame(PaymentStatus::Canceled, $this->reload($payment)->getStatus());
        $this->assertSame('get', $this->stripe->sent[array_key_last($this->stripe->sent)]['method']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function provideMerchantCancels(): iterable
    {
        yield 'Stripe cancels it' => [FakeStripe::intent('canceled'), 200];
        yield 'it was canceled already' => [[
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_unexpected_state',
                'message' => 'You cannot cancel this PaymentIntent because it has a status of canceled.',
            ],
        ], 400];
    }

    public function testShouldIgnoreAWebhookForAnIntentThatWasReplaced(): void
    {
        [$payment, $token] = $this->challengedPayment();
        $this->stripe->willAnswer($this->challenge())->willAnswer(FakeStripe::intent('canceled'))->willCharge([
            'id' => 'pi_2',
        ] + $this->challenge());
        $this->executeInANewRequest(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_2')));
        $sent = count($this->stripe->sent);

        $notify = $this->payum->getTokenIssuer()->create(TokenPurpose::Notify, 'stripe', $payment);
        $this->gateway()->execute(NotifyCommand::forToken($notify)->withEvent(
            WebhookEvent::verified([], 'evt_1', 'payment_intent.canceled', reference: 'pi_1', merchantReference: MerchantReference::of(new Identity($payment->getNumber(), Payment::class))),
        ));

        $this->assertCount($sent, $this->stripe->sent);
        $this->assertSame('pi_2', $this->reload($payment)->getDetails()[StripeState::INTENT]['id']);
    }

    public function testShouldLeaveAnIntentAloneThatAnotherRequestConfirmed(): void
    {
        $this->stripe->willStart()->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_unexpected_state',
                'message' => 'You cannot confirm this PaymentIntent because it has already succeeded.',
            ],
        ], 400)->willAnswer(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($this->payment(), paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
    }

    public function testShouldLeaveAnIntentAloneThatWasPaidBeforeItCouldBeUpdated(): void
    {
        $payment = $this->payment();
        $this->stripe->willStart()->willDecline('card_declined');
        $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));

        $this->stripe->willAnswer($this->failedChallenge())->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_unexpected_state',
                'message' => 'This PaymentIntent could not be updated because it has a status of succeeded.',
            ],
        ], 400)->willAnswer(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_2')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
    }

    public function testShouldKeepNoCardDataWhereverTheConnectionIsLost(): void
    {
        $payment = $this->payment();
        $payment->setCreditCard($this->card());
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $command = new CaptureCommand($token, $payment, idempotencyKey: 'key-1');

        // While the card becomes a payment method, the intent is created, and it is confirmed.
        $this->stripe->willHangUp();
        $this->executeInANewRequest($command, ApiConnectionException::class);
        $this->assertNoCardData(serialize($this->reload($payment)) . json_encode($payment->getDetails()));
        $this->stripe->willAnswer($this->paymentMethod())->willHangUp();
        $this->executeInANewRequest($command, ApiConnectionException::class);
        $this->assertNoCardData(serialize($this->reload($payment)) . json_encode($payment->getDetails()));
        $this->stripe->willAnswer($this->paymentMethod())->willStart()->willHangUp();
        $this->executeInANewRequest($command, ApiConnectionException::class);
        $this->assertNoCardData(serialize($this->reload($payment)) . json_encode($payment->getDetails()));

        $this->assertSame($this->stripe->sent[0]['params'], $this->stripe->sent[3]['params']);
        $this->assertSame($this->keyOf(0), $this->keyOf(3));
        $this->assertSame($this->stripe->sent[2]['params'], $this->stripe->sent[4]['params']);
        $this->assertSame($this->keyOf(2), $this->keyOf(4));
    }

    public function testShouldReadAStateWithoutTheCurrencyOfTheTotal(): void
    {
        $this->assertSame(PaymentStatus::Captured, StripeState::status(new ArrayObject([
            StripeState::INTENT => [
                'id' => 'pi_1',
                'status' => 'succeeded',
                'amount' => 1234,
                'amount_received' => 1234,
                'amount_refunded' => 0,
                'currency' => 'eur',
            ],
        ])));
    }

    public function testShouldChargeTheCardTheCustomerTypesIn(): void
    {
        $this->turnTheCardFormOn();
        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');

        $result = $this->gateway()->execute(CaptureCommand::forToken($token));
        $this->assertAsksForACard($result);
        $page = $this->render($result);
        $this->assertStringContainsString('name="payum_card[number]"', $page);

        $this->post([
            'cvc' => '',
        ]);
        $result = $this->gateway()->execute(CaptureCommand::forToken($token));
        $this->assertAsksForACard($result);
        $this->assertNoCardData($this->render($result));
        $this->assertSame([], $this->stripe->sent);

        $this->stripe->willAnswer($this->paymentMethod())->willCharge($this->challenge());
        $this->post();
        $result = $this->gateway()->execute(CaptureCommand::forToken($token));
        $this->assertInstanceOf(Challenge::class, $result->next);
        $this->assertSame(self::NUMBER, $this->stripe->sent[0]['params']['card']['number']);
        $this->assertNoCardData(serialize($result) . serialize($this->reload($payment)) . json_encode($this->reload($payment)->getDetails()));

        // The customer is back from their bank, which does not post anything.
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));
        $this->executeInANewRequest(CaptureCommand::forToken($token));
        $this->assertCount(4, $this->stripe->sent);
        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    public function testShouldNotTakeACardNumberUnlessTheFormIsTurnedOn(): void
    {
        $token = $this->payum->prepare('stripe', $this->payment(), 'done.php');
        $this->post();

        try {
            $this->gateway()->execute(CaptureCommand::forToken($token));
            $this->fail('A posted card should not be read.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('no payment method to charge', $e->getMessage());
            $this->assertSame([], $this->stripe->sent);
        }
    }

    public function testShouldReportTheFailureAgainWithoutTheForm(): void
    {
        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $this->stripe->willStart()->willDecline('card_declined');
        $this->executeInANewRequest(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_1')));
        $sent = count($this->stripe->sent);

        $this->stripe->willAnswer($this->failedChallenge());
        $result = $this->gateway()->execute(CaptureCommand::forToken($token));

        $this->assertSame(FailureReason::AuthenticationRequired, $result->failure?->reason);
        $this->assertNull($result->next);
        $this->assertCount($sent + 1, $this->stripe->sent);
    }

    public function testShouldNotStartAgainWhenTheFormIsSentTwice(): void
    {
        $this->turnTheCardFormOn();
        $token = $this->payum->prepare('stripe', $this->payment(), 'done.php');
        $this->stripe->willAnswer($this->paymentMethod())->willCharge($this->challenge())->willAnswer($this->challenge());
        $this->post();

        $this->gateway()->execute(CaptureCommand::forToken($token));
        $result = $this->gateway()->execute(CaptureCommand::forToken($token));

        $this->assertInstanceOf(Challenge::class, $result->next);
        $this->assertSame(['post', 'post', 'post', 'get'], array_column($this->stripe->sent, 'method'));
    }

    public function testShouldAuthorizeTheCardTheCustomerTypesIn(): void
    {
        $this->turnTheCardFormOn();
        $payment = $this->payment();
        $this->storage()->update($payment);
        $token = $this->payum->getTokenIssuer()->create(TokenPurpose::Authorize, 'stripe', $payment, 'done.php');
        $this->assertAsksForACard($this->gateway()->execute(AuthorizeCommand::forToken($token)));

        $this->stripe->willAnswer($this->paymentMethod())->willCharge(FakeStripe::intent('requires_capture'));
        $this->post();

        $this->assertSame(PaymentStatus::Authorized, $this->gateway()->execute(AuthorizeCommand::forToken($token))->status);
        $this->assertSame('manual', $this->stripe->sent[1]['params']['capture_method']);
    }

    public function testShouldCarryNothingOverToAnotherIntent(): void
    {
        $state = new ArrayObject();
        StripeState::writeIntent($state, PaymentIntent::constructFrom(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'amount_refunded' => 1234,
                'disputed' => true,
            ]),
        ])), 5000);
        StripeState::writeDispute($state, 'lost');
        StripeState::writeIntent($state, PaymentIntent::constructFrom(FakeStripe::intent('succeeded', [
            'id' => 'pi_2',
            'latest_charge' => 'ch_2',
        ])));

        $this->assertSame(PaymentStatus::Captured, StripeState::status($state));
    }

    public function testShouldLeaveAPartialChargeAloneWhenTheCustomerComesBack(): void
    {
        [$payment, $token] = $this->challengedPayment(500);
        $partial = [
            'amount' => 500,
        ] + $this->challenge();
        $this->stripe->willAnswer($partial)->willAnswer($partial);

        $this->gateway()->execute(CaptureCommand::forToken($token));

        $payment->setTotalAmount(5000);
        $this->storage()->update($payment);

        $this->assertInstanceOf(Challenge::class, $this->gateway()->execute(CaptureCommand::forToken($token))->next);
        $this->assertSame(['post', 'post', 'get', 'get'], array_column($this->stripe->sent, 'method'));
    }

    public function testShouldStayCapturedWhenTheTotalChangesAfterwards(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'))->willAnswer(FakeStripe::intent('succeeded'));

        $payment = $this->payment();
        $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));
        $payment->setTotalAmount(5000);
        $payment->setCurrencyCode('USD');

        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(SyncCommand::forPayment($payment))->status);
    }

    public function testShouldMeasureACapturedAuthorizationAgainstTheRaisedTotal(): void
    {
        $payment = $this->authorizedPayment();
        $payment->setTotalAmount(5000);
        $this->stripe->willAnswer(FakeStripe::intent('requires_capture'))->willAnswer(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
    }

    public function testShouldGiveUpTheFirstAttemptWhenTheCustomerComesWithAnotherMethod(): void
    {
        $this->stripe->willCharge($this->challenge())->willAnswer($this->challenge());
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'id' => 'pi_2',
        ]));

        $token = $this->payum->prepare('stripe', $this->payment(), 'done.php');
        $this->gateway()->execute(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_1')));
        $result = $this->gateway()->execute(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_2')));

        $this->assertSame('pi_2', $result->transactionId);
        $this->assertSame('/v1/payment_intents/pi_1/cancel', $this->stripe->sent[3]['path']);
        $this->assertSame('pm_2', $this->stripe->sent[4]['params']['payment_method']);
    }

    public function testShouldReportAFailed3dSecureAndTakeAnotherMethod(): void
    {
        $this->turnTheCardFormOn();
        $this->stripe->willCharge($this->challenge())->willAnswer($this->failedChallenge());
        $this->stripe->willAnswer($this->failedChallenge())->willAnswer($this->failedChallenge());
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $this->gateway()->execute(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_1')));

        $result = $this->gateway()->execute(CaptureCommand::forToken($token));
        $this->assertSame(FailureReason::AuthenticationRequired, $result->failure?->reason);

        $this->assertAsksForACard($this->gateway()->execute(CaptureCommand::forToken($token)));

        $this->gateway()->execute(CaptureCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_2')));

        $this->assertSame(PaymentStatus::Captured, $this->reload($payment)->getStatus());
    }

    /**
     * @dataProvider provideVisits
     *
     * @param array<string, string> $query
     */
    public function testShouldTryAStoredMethodAgainOnlyAfterTheCustomerHeardItFailed(array $query, bool $charged): void
    {
        $this->payum = $this->build((new ServerRequest('GET', 'https://shop.example.com/capture.php'))->withQueryParams($query));
        $this->stripe->willAnswer($this->failedChallenge());
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        // A webhook recorded the failure.
        $payment = $this->payment([
            StripeState::INTENT => [
                'id' => 'pi_1',
                'status' => 'requires_payment_method',
                'amount' => 1234,
            ],
        ]);
        $payment->setStoredPaymentMethod($this->storedMethod());
        $result = $this->gateway()->execute(new CaptureCommand($this->payum->prepare('stripe', $payment, 'done.php'), $payment));

        $this->assertSame($charged, $result->isSuccessful());
        $this->assertCount($charged ? 3 : 1, $this->stripe->sent);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function provideVisits(): iterable
    {
        yield 'coming back from the bank' => [[
            'payment_intent' => 'pi_1',
        ], false];
        yield 'starting over' => [[], true];
    }

    public function testShouldReportADeclineAndLetThePaymentBeTriedAgain(): void
    {
        $this->stripe->willStart()->willDecline('card_declined', 'insufficient_funds');
        $this->stripe->willAnswer($this->failedChallenge())->willCharge(FakeStripe::intent('succeeded'));

        $payment = $this->payment();
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertSame(FailureReason::InsufficientFunds, $result->failure?->reason);
        $this->assertNull($result->status);

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_2')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('/v1/payment_intents/pi_1/confirm', $this->stripe->sent[4]['path']);
        $this->assertSame('pm_2', $this->stripe->sent[4]['params']['payment_method']);
    }

    public function testShouldNotChargeTwice(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'))->willAnswer(FakeStripe::intent('succeeded'));

        $command = CaptureCommand::forPayment($this->payment(), paymentMethod: new TokenizedMethod('pm_1'));
        $this->gateway()->execute($command);
        $result = $this->gateway()->execute($command);

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame(['post', 'post', 'get'], array_column($this->stripe->sent, 'method'));
    }

    public function testShouldChargePartOfAPayment(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'amount' => 500,
            'amount_received' => 500,
        ]));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($this->payment(), 500, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $result->status);
        $this->assertInstanceOf(CaptureResult::class, $result);
        $this->assertSame(500, $result->capturedAmount);
        $this->assertSame(500, $this->stripe->sent[0]['params']['amount']);
    }

    public function testShouldCaptureAnAuthorizationInFull(): void
    {
        $payment = $this->authorizedPayment();
        $this->stripe->willAnswer(FakeStripe::intent('requires_capture'))->willAnswer(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment));

        $this->assertSame('manual', $this->stripe->sent[0]['params']['capture_method']);
        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('/v1/payment_intents/pi_1/capture', $this->stripe->sent[3]['path']);
        $this->assertArrayNotHasKey('amount_to_capture', $this->stripe->sent[3]['params']);
    }

    public function testShouldCapturePartOfAnAuthorization(): void
    {
        $payment = $this->authorizedPayment();
        $this->stripe->willAnswer(FakeStripe::intent('requires_capture'))->willAnswer(FakeStripe::intent('succeeded', [
            'amount_received' => 500,
        ]));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, 500, 'key-2'));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $result->status);
        $this->assertInstanceOf(CaptureResult::class, $result);
        $this->assertSame(500, $result->capturedAmount);
        $this->assertSame(500, $this->stripe->sent[3]['params']['amount_to_capture']);
        $this->assertContains('Idempotency-Key: key-2', $this->stripe->sent[3]['headers']);
    }

    public function testShouldAuthorizeAfter3dSecure(): void
    {
        $this->stripe->willCharge($this->challenge())->willAnswer(FakeStripe::intent('requires_capture'));

        $payment = $this->payment();
        $this->payum->getStorage(Payment::class)->update($payment);
        $token = $this->payum->getTokenIssuer()->create(TokenPurpose::Authorize, 'stripe', $payment, 'done.php');
        $result = $this->gateway()->execute(AuthorizeCommand::forToken($token, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertInstanceOf(Challenge::class, $result->next);

        $this->gateway()->execute(AuthorizeCommand::forToken($token));

        $this->assertSame(PaymentStatus::Authorized, $this->reload($payment)->getStatus());
    }

    public function testShouldReleaseAnAuthorization(): void
    {
        $payment = $this->authorizedPayment();
        $this->stripe->willAnswer(FakeStripe::intent('canceled'));

        $this->assertSame(PaymentStatus::Canceled, $this->gateway()->execute(CancelCommand::forPayment($payment))->status);
    }

    public function testShouldSaveTheMethodAndChargeItLaterWithoutTheCustomer(): void
    {
        $customer = new Customer();
        $customer->setCustomerId('42');
        $method = new StoredPaymentMethod();
        $method->setCustomer($customer);
        $payment = $this->payment();
        $payment->setCustomer($customer);
        $payment->setStoredPaymentMethod($method);

        $this->stripe->willAnswer([
            'id' => 'cus_1',
            'object' => 'customer',
        ]);
        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'latest_charge' => FakeStripe::charge([
                'customer' => 'cus_1',
                'payment_method' => 'pm_1',
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                    ],
                ],
            ]),
        ]));
        $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertSame('pm_1', $method->getReference());
        $this->assertSame(PaymentMethodType::Card, $method->getType());
        $this->assertSame('off_session', $this->stripe->sent[1]['params']['setup_future_usage']);
        $this->assertArrayNotHasKey('off_session', $this->stripe->sent[2]['params']);

        $this->stripe->willCharge(FakeStripe::intent('succeeded', [
            'id' => 'pi_2',
        ]));
        $renewal = $this->payment();
        $renewal->setCustomer($customer);
        $renewal->setStoredPaymentMethod($method);
        $result = $this->gateway()->execute(CaptureCommand::forPayment($renewal, reason: ChargeReason::Recurring));

        $this->assertSame('pi_2', $result->transactionId);
        $this->assertSame('pm_1', $this->stripe->sent[3]['params']['payment_method']);
        $this->assertSame('cus_1', $this->stripe->sent[3]['params']['customer']);
        $this->assertSame('true', $this->stripe->sent[4]['params']['off_session']);
    }

    public function testShouldPreferTheMethodOnTheCommandToTheStoredOne(): void
    {
        $method = $this->storedMethod();
        $payment = $this->payment();
        $payment->setStoredPaymentMethod($method);
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_new')));

        $this->assertSame('pm_new', $this->stripe->sent[0]['params']['payment_method']);
        $this->assertSame('pm_stored', $method->getReference());
    }

    public function testShouldTurnThePaymentsCardIntoAPaymentMethodAndKeepNoneOfIt(): void
    {
        $this->stripe->willAnswer($this->paymentMethod())->willCharge($this->challenge());
        $this->stripe->willAnswer(FakeStripe::intent('succeeded', [
            'payment_method' => $this->paymentMethod(),
        ]));

        $payment = $this->payment();
        $payment->setCreditCard($this->card());
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $result = $this->gateway()->execute(new CaptureCommand($token, $payment, idempotencyKey: 'key-1'));
        $this->payum->getStorage(Payment::class)->update($payment);

        $this->assertInstanceOf(Challenge::class, $result->next);
        $this->assertSame([
            'number' => self::NUMBER,
            'exp_month' => 12,
            'exp_year' => 2030,
            'cvc' => self::CVC,
        ], $this->stripe->sent[0]['params']['card']);
        $this->assertSame('pm_1', $this->stripe->sent[1]['params']['payment_method']);

        $persisted = $this->reload($payment);
        $this->assertNull($persisted->getCreditCard()?->getNumber());
        $this->assertNoCardData(serialize($persisted));
        $this->assertNoCardData(serialize($payment));
        $this->assertNoCardData((string) json_encode($payment->getDetails()));
        $this->assertNoCardData(serialize($result));

        // The card is still on the payment, but this is the same attempt coming back.
        $result = $this->gateway()->execute(new CaptureCommand($token, $payment));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertCount(4, $this->stripe->sent);
    }

    public function testShouldNotNameTheCardWhenStripeRefusesRawCards(): void
    {
        $this->stripe->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'Sending credit card numbers directly to the Stripe API is generally unsafe.',
            ],
        ], 400);

        $payment = $this->payment();
        $payment->setCreditCard($this->card());

        try {
            $this->gateway()->execute(CaptureCommand::forPayment($payment));
            $this->fail('A fault is not a decline.');
        } catch (InvalidRequestException $e) {
            $this->assertNoCardData((string) $e);
            $this->assertNoCardData((string) json_encode($payment->getDetails()));
        }
    }

    public function testShouldReportADeclinedCardWithoutNamingIt(): void
    {
        $this->stripe->willAnswer($this->paymentMethod())->willStart()->willDecline('incorrect_cvc');

        $payment = $this->payment();
        $payment->setCreditCard($this->card());
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment));

        $this->assertSame('incorrect_cvc', $result->failure?->code);
        $this->assertNoCardData(serialize($result));
    }

    public function testShouldAskForAMethodWhenThereIsNone(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no payment method to charge');

        $this->gateway()->execute(CaptureCommand::forPayment($this->payment()));
    }

    public function testShouldNotChargeAPaymentA1xGatewayTook(): void
    {
        $payment = $this->payment(FakeStripe::charge());
        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('ch_1', $result->transactionId);
        $this->assertSame([], $this->stripe->sent);

        $this->gateway()->execute($status = new GetHumanStatus($payment));
        $this->assertTrue($status->isCaptured());
    }

    public function testShouldRefundAPaymentA1xGatewayTook(): void
    {
        $this->stripe->willAnswer([
            'id' => 're_1',
            'object' => 'refund',
            'status' => 'succeeded',
            'amount' => 1234,
        ]);
        $this->stripe->willAnswer(FakeStripe::charge([
            'refunded' => true,
            'amount_refunded' => 1234,
        ]));

        $result = $this->gateway()->execute(RefundCommand::forPayment($this->payment(FakeStripe::charge())));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
    }

    public function testShouldSayHowToCaptureA1xAuthorization(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Stripe Dashboard');

        $this->gateway()->execute(CaptureCommand::forPayment($this->payment(FakeStripe::charge([
            'captured' => false,
        ]))));
    }

    public function testShouldChargeAgainWhatFailedOnA1xGateway(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $payment = $this->payment(FakeStripe::charge([
            'status' => 'failed',
            'paid' => false,
        ]));
        $this->gateway()->execute(CaptureCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));

        $this->assertSame(PaymentStatus::Captured, StripeState::status(new ArrayObject($payment->getDetails())));
    }

    public function testShouldAnswerA1xCaptureRequest(): void
    {
        $this->stripe->willAnswer($this->paymentMethod())->willCharge($this->challenge());

        $payment = $this->payment();
        $payment->setCreditCard($this->card());
        $capture = new Capture($this->payum->prepare('stripe', $payment, 'done.php'));
        $capture->setModel($payment);

        $reply = $this->gateway()->execute($capture, true);

        $this->assertInstanceOf(HttpRedirect::class, $reply);
        $this->assertSame('https://hooks.stripe.com/3ds/1', $reply->getUrl());
    }

    /**
     * Runs with everything read from storage again.
     *
     * @param class-string<Throwable>|null $throws
     */
    private function executeInANewRequest(CaptureCommand $command, ?string $throws = null): void
    {
        $this->payum = $this->build(new ServerRequest('GET', 'https://shop.example.com/capture.php'));
        $thrown = null;

        try {
            $this->gateway()->execute($command);
        } catch (ApiErrorException $e) {
            $thrown = $e::class;
        }

        $this->assertSame($throws, $thrown);
    }

    private function keyOf(int $request): string
    {
        return implode('', preg_grep('/^Idempotency-Key: /', $this->stripe->sent[$request]['headers']) ?: []);
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(array $fields = []): void
    {
        $this->payum = $this->build((new ServerRequest('POST', 'https://shop.example.com/capture.php'))->withParsedBody([
            CardForm::FIELD => $fields + [
                'holder' => 'Jane Doe',
                'number' => self::NUMBER,
                'expiry' => '12/99',
                'cvc' => self::CVC,
            ],
        ]));
    }

    private function assertAsksForACard(Result $result): void
    {
        $this->assertSame(PaymentStatus::Pending, $result->status);
        $this->assertInstanceOf(RenderTemplate::class, $result->next);
        $this->assertSame(CardForm::TEMPLATE, $result->next->template);
    }

    private function render(Result $result): string
    {
        $this->assertInstanceOf(RenderTemplate::class, $result->next);

        return $this->payum->renderer()->render($result->next->template, $result->next->context);
    }

    private function assertNoCardData(string $output): void
    {
        $this->assertStringNotContainsString(self::NUMBER, $output);
        $this->assertDoesNotMatchRegularExpression('/\b' . self::CVC . '\b/', $output);
    }

    /**
     * @return array{Payment, TokenInterface}
     */
    private function challengedPayment(?int $amount = null): array
    {
        $this->stripe->willCharge((null === $amount ? [] : [
            'amount' => $amount,
        ]) + $this->challenge());

        $payment = $this->payment();
        $token = $this->payum->prepare('stripe', $payment, 'done.php');
        $this->gateway()->execute(new CaptureCommand($token, $payment, $amount, paymentMethod: new TokenizedMethod('pm_1')));

        return [$payment, $token];
    }

    private function authorizedPayment(): Payment
    {
        $this->stripe->willCharge(FakeStripe::intent('requires_capture'));

        $payment = $this->payment();
        $result = $this->gateway()->execute(AuthorizeCommand::forPayment($payment, paymentMethod: new TokenizedMethod('pm_1')));
        $this->assertSame(PaymentStatus::Authorized, $result->status);

        return $payment;
    }

    private function storedMethod(): StoredPaymentMethod
    {
        $method = new StoredPaymentMethod();
        $method->apply(StoredPaymentMethodDetails::active('pm_stored', PaymentMethodType::Card));

        return $method;
    }

    private function card(): CreditCard
    {
        $card = new CreditCard();
        $card->setHolder('Jane Doe');
        $card->setNumber(self::NUMBER);
        $card->setSecurityCode(self::CVC);
        $card->setExpireAt(new DateTime('2030-12-31'));

        return $card;
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentMethod(): array
    {
        return [
            'id' => 'pm_1',
            'object' => 'payment_method',
            'type' => 'card',
            'card' => [
                'last4' => '4242',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function challenge(): array
    {
        return FakeStripe::intent('requires_action', [
            'payment_method' => $this->paymentMethod(),
            'next_action' => [
                'type' => 'redirect_to_url',
                'redirect_to_url' => [
                    'url' => 'https://hooks.stripe.com/3ds/1',
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function failedChallenge(): array
    {
        return FakeStripe::intent('requires_payment_method', [
            'last_payment_error' => [
                'code' => 'payment_intent_authentication_failure',
                'message' => 'The provided payment method has failed authentication.',
            ],
        ]);
    }

    private function turnTheCardFormOn(): void
    {
        $this->cardForm = true;
        $this->payum = $this->build(new ServerRequest('GET', 'https://shop.example.com/capture.php'));
    }

    /**
     * @return Payum<object>
     */
    private function build(ServerRequestInterface $request): Payum
    {
        return (new PayumBuilder())
            ->addDefaultStorages()
            ->addGlobalService(ServerRequestInterface::class, $request)
            ->addStorage(Payment::class, $this->storage())
            ->registerGateway('stripe', new StripeDirectConfig('pk_test_1', 'sk_test_1', cardForm: $this->cardForm))
            ->getPayum();
    }

    /**
     * @return FilesystemStorage<object>
     */
    private function storage(): FilesystemStorage
    {
        return new FilesystemStorage(sys_get_temp_dir(), Payment::class, 'number');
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
    private function payment(array $details = []): Payment
    {
        $payment = new Payment();
        $payment->setNumber(uniqid('payment-', true));
        $payment->setTotalAmount(1234);
        $payment->setCurrencyCode('EUR');
        $payment->setDetails($details);

        return $payment;
    }

    /**
     * What a later request reads. The storage in use would hand back the same object.
     */
    private function reload(Payment $payment): Payment
    {
        $found = $this->storage()->find($payment->getNumber());
        $this->assertInstanceOf(Payment::class, $found);

        return $found;
    }
}
