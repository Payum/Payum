<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\DeletePaymentMethodCommand;
use Payum\Core\Command\SavePaymentMethodCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Gateway\Capability;
use Payum\Core\Model\Payment;
use Payum\Core\Request\Capture;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\StoredPaymentMethodStatus;
use Payum\Core\Security\TokenPurpose;
use Payum\Stripe\StripeJsGateway;
use Payum\Stripe\StripeJsPage;
use Payum\Stripe\Tests\Fixture\FakeStripe;
use Payum\Stripe\Tests\Fixture\StripeJsTestCase;
use Stripe\Exception\ApiConnectionException;
use Stripe\Util\ApiVersion;
use Symfony\Component\HttpFoundation\Request;

final class StripeJsGatewayTest extends StripeJsTestCase
{
    public function testShouldDescribeTheGateway(): void
    {
        $gateway = new StripeJsGateway();

        $this->assertSame('Stripe.js', $gateway->name());

        foreach ([Capability::PartialCapture, Capability::StoredPaymentMethods, Capability::Recurring, Capability::CancelAtPeriodEnd, Capability::PartialRefund] as $capability) {
            $this->assertContains($capability, $gateway->capabilities());
        }
    }

    public function testShouldShowThePaymentElementFirst(): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('requires_payment_method'));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Capture, $payment);

        $response = $this->payum->capture(Request::create($token->getTargetUrl()));
        $html = (string) $response->getContent();

        $this->assertShowsPage($response, 'pi_1_secret_x');
        $this->assertStringContainsString('data-publishable-key="pk_test_1"', $html);
        $this->assertStringContainsString('data-return-url="' . htmlspecialchars($token->getTargetUrl()) . '"', $html);
        $this->assertStringContainsString('https://js.stripe.com/' . ApiVersion::CURRENT_MAJOR . '/stripe.js', $html);
        $this->assertStringContainsString('Two &quot;blue&quot; shirts', $html);
        $this->assertStringContainsString('role="alert"', $html);

        $sent = $this->stripe->sent[0];
        $this->assertSame('/v1/payment_intents', $sent['path']);
        $this->assertSame(1234, $sent['params']['amount']);
        $this->assertSame('eur', $sent['params']['currency']);
        $this->assertSame('automatic', $sent['params']['capture_method']);
        $this->assertEquals([
            'enabled' => true,
        ], $sent['params']['automatic_payment_methods']);

        $this->assertSame(PaymentStatus::Pending, $payment->getStatus());
        $this->assertSame('pi_1', $payment->getDetails()['payment_intent']['id']);
        $this->assertKeepsNoSecret($payment);
    }

    public function testShouldEscapeWhatItPutsOnThePage(): void
    {
        $attack = '"></form><script>alert(1)</script>';
        $payment = $this->payment();
        $payment->setDescription($attack);
        $html = $this->payum->renderer()->render(StripeJsPage::TEMPLATE, [
            'publishableKey' => $attack,
            'clientSecret' => $attack,
            'returnUrl' => $attack,
            'mode' => $attack,
            'error' => $attack,
            'subject' => $payment,
        ]);

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('"></form>', $html);
    }

    public function testShouldReadThePaymentFromStripeWhenTheCustomerReturns(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('succeeded'));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->payum->capture(Request::create($token->getTargetUrl()));
        $response = $this->payum->capture(Request::create($token->getTargetUrl() . '&payment_intent=pi_other&redirect_status=failed'));

        $this->assertRedirectsToShop($response);
        $this->assertSame(['post /v1/payment_intents', 'get /v1/payment_intents/pi_1'], $this->calls());
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());
        $this->assertKeepsNoSecret($payment);
    }

    public function testShouldShowTheSameIntentWhenThePageIsReloaded(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_payment_method'));
        $token = $this->token(TokenPurpose::Capture, $this->payment());

        $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertShowsPage($this->payum->capture(Request::create($token->getTargetUrl())), 'pi_1_secret_x');
        $this->assertSame(['post /v1/payment_intents', 'get /v1/payment_intents/pi_1'], $this->calls());
    }

    public function testShouldChargeTheAmountThePaymentHasNow(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_payment_method', [
                'amount' => 999,
            ]));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->payum->capture(Request::create($token->getTargetUrl()));
        $payment->setTotalAmount(999);
        $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertSame('post', $this->stripe->sent[2]['method']);
        $this->assertSame('/v1/payment_intents/pi_1', $this->stripe->sent[2]['path']);
        $this->assertSame(999, $this->stripe->sent[2]['params']['amount']);
        $this->assertSame(999, $payment->getDetails()['payment_intent']['amount']);
    }

    public function testShouldLetTheCustomerTryAgainAfterADecline(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_payment_method', [
                'last_payment_error' => [
                    'type' => 'card_error',
                    'code' => 'card_declined',
                    'message' => 'Your card was declined.',
                ],
            ]))
            ->willAnswer(FakeStripe::intent('succeeded'));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->payum->capture(Request::create($token->getTargetUrl()));
        $declined = $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertShowsPage($declined, 'pi_1_secret_x');
        $this->assertStringContainsString('Your card was declined.', (string) $declined->getContent());
        $this->assertRedirectsToShop($this->payum->capture(Request::create($token->getTargetUrl())));
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());
    }

    public function testShouldNotShowTheCustomerAnErrorWrittenForDevelopers(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_payment_method', [
                'last_payment_error' => [
                    'type' => 'api_error',
                    'message' => 'Internal detail',
                ],
            ]));
        $token = $this->token(TokenPurpose::Capture, $this->payment());

        $this->payum->capture(Request::create($token->getTargetUrl()));
        $html = (string) $this->payum->capture(Request::create($token->getTargetUrl()))->getContent();

        $this->assertStringNotContainsString('Internal detail', $html);
        $this->assertStringContainsString('use another payment method', $html);
    }

    /**
     * @dataProvider provideIntentsTheCustomerIsDoneWith
     *
     * @param array<string, mixed> $overrides
     */
    public function testShouldWaitForAPaymentTheCustomerIsDoneWith(string $status, array $overrides): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent($status, $overrides));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertRedirectsToShop($this->payum->capture(Request::create($token->getTargetUrl())));
        $this->assertSame(PaymentStatus::Pending, $payment->getStatus());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideIntentsTheCustomerIsDoneWith(): iterable
    {
        yield 'processing' => ['processing', []];
        yield 'voucher' => ['requires_action', [
            'next_action' => [
                'type' => 'boleto_display_details',
            ],
        ]];
        yield 'bank transfer' => ['requires_action', [
            'next_action' => [
                'type' => 'display_bank_transfer_instructions',
            ],
        ]];
    }

    public function testShouldShowThePageAgainWhenAuthenticationWasLeftUnfinished(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_action', [
                'next_action' => [
                    'type' => 'use_stripe_sdk',
                ],
            ]));
        $token = $this->token(TokenPurpose::Capture, $this->payment());

        $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertShowsPage($this->payum->capture(Request::create($token->getTargetUrl())), 'pi_1_secret_x');
    }

    public function testShouldNotTakeAPaymentTheMerchantCanceled(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('canceled'))
            ->willAnswer(FakeStripe::intent('canceled'));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->payum->capture(Request::create($token->getTargetUrl()));
        $this->gateway()->execute(CancelCommand::forPayment($payment));
        $response = $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(3, $this->stripe->sent);
        $this->assertSame('pi_1', $payment->getDetails()['payment_intent']['id']);
        $this->assertSame(PaymentStatus::Canceled, $payment->getStatus());
    }

    public function testShouldNotCreateAnIntentWithoutAPageToShow(): void
    {
        $payment = $this->payment();
        $this->payum->getStorage(Payment::class)->update($payment);

        try {
            $this->gateway()->execute(CaptureCommand::forPayment($payment));
            $this->fail('A payment without a token or a stored method should be refused.');
        } catch (LogicException) {
            $this->assertSame([], $this->stripe->sent);
        }
    }

    public function testShouldAuthorizeAndThenCaptureAPart(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('requires_capture'))
            ->willAnswer(FakeStripe::intent('requires_capture'))
            ->willAnswer(FakeStripe::intent('succeeded', [
                'amount_received' => 1000,
                'latest_charge' => FakeStripe::charge([
                    'amount_captured' => 1000,
                ]),
            ]));
        $payment = $this->payment();
        $token = $this->token(TokenPurpose::Authorize, $payment);

        $first = $this->gateway()->execute(new AuthorizeCommand($token));
        $this->assertInstanceOf(RenderTemplate::class, $first->next);
        $this->assertSame('manual', $this->stripe->sent[0]['params']['capture_method']);

        $this->assertSame(PaymentStatus::Authorized, $this->gateway()->execute(new AuthorizeCommand($token))->status);

        $result = $this->gateway()->execute(CaptureCommand::forPayment($payment, 1000, idempotencyKey: 'key-1'));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $result->status);
        $this->assertSame('/v1/payment_intents/pi_1/capture', $this->stripe->sent[3]['path']);
        $this->assertSame(1000, $this->stripe->sent[3]['params']['amount_to_capture']);
        $this->assertContains('Idempotency-Key: key-1', $this->stripe->sent[3]['headers']);
    }

    public function testShouldSaveTheMethodWhilePaying(): void
    {
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willAnswer(FakeStripe::intent('succeeded', [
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
            ]));
        $method = $this->method();
        $token = $this->token(TokenPurpose::Capture, $this->payment($method));

        $this->payum->capture(Request::create($token->getTargetUrl()));
        $this->payum->capture(Request::create($token->getTargetUrl()));

        $this->assertSame('off_session', $this->stripe->sent[0]['params']['setup_future_usage']);
        $this->assertSame('cus_1', $this->stripe->sent[0]['params']['customer']);
        $this->assertSame('pm_1', $method->getReference());
        $this->assertSame('4242', $method->getLast4());
    }

    public function testShouldChargeAStoredMethodWithoutTheCustomer(): void
    {
        $this->stripe->willCharge(FakeStripe::intent('succeeded'));

        $result = $this->gateway()->execute(CaptureCommand::forPayment($this->storedPayment()));

        $this->assertSame(PaymentStatus::Captured, $result->status);
        $this->assertSame('pm_1', $this->stripe->sent[0]['params']['payment_method']);
        $this->assertSame('true', $this->stripe->sent[1]['params']['off_session']);
    }

    public function testShouldReportADeclinedStoredMethodAndLetItBeChargedAgain(): void
    {
        $payment = $this->storedPayment();
        $this->stripe->willDecline('card_declined', 'insufficient_funds');

        $declined = $this->gateway()->execute(CaptureCommand::forPayment($payment));

        $this->assertTrue($declined->isFailed());
        $this->assertSame(FailureReason::InsufficientFunds, $declined->failure?->reason);

        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
    }

    public function testShouldChargeAStoredMethodOnTheIntentOfAnOpenPage(): void
    {
        $payment = $this->storedPayment();
        $payment->setDetails([
            'payment_intent' => [
                'id' => 'pi_1',
                'status' => 'requires_payment_method',
            ],
        ]);
        $this->stripe
            ->willAnswer(FakeStripe::intent('requires_payment_method'))
            ->willCharge(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
        $this->assertSame(['get /v1/payment_intents/pi_1', 'post /v1/payment_intents/pi_1', 'post /v1/payment_intents/pi_1/confirm'], $this->calls());
    }

    public function testShouldNotChargeAStoredMethodAgainWhenTheAnswerWasLost(): void
    {
        $payment = $this->storedPayment();
        $this->stripe->willStart()->willHangUp();

        try {
            $this->gateway()->execute(CaptureCommand::forPayment($payment));
            $this->fail('The connection was lost.');
        } catch (ApiConnectionException) {
        }

        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::Captured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
        $this->assertSame(['post /v1/payment_intents', 'post /v1/payment_intents/pi_1/confirm', 'get /v1/payment_intents/pi_1'], $this->calls());
    }

    public function testShouldNotCallAPaymentPaidWhenItsTotalWasRaisedWhileThePageWasOpen(): void
    {
        $payment = $this->storedPayment();
        $payment->setDetails([
            'payment_intent' => [
                'id' => 'pi_1',
                'status' => 'requires_payment_method',
                'total' => 1234,
                'total_currency' => 'EUR',
            ],
        ]);
        $payment->setTotalAmount(5000);
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));

        $this->assertSame(PaymentStatus::PartiallyCaptured, $this->gateway()->execute(CaptureCommand::forPayment($payment))->status);
    }

    public function testShouldNotChargeAPaymentThe1xGatewayTookAlready(): void
    {
        $payment = $this->payment();
        $payment->setDetails(FakeStripe::charge());
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->assertRedirectsToShop($this->payum->capture(Request::create($token->getTargetUrl())));
        $this->assertSame([], $this->stripe->sent);
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());
    }

    public function testShouldAnswerA1xCaptureRequest(): void
    {
        $this->stripe->willAnswer(FakeStripe::intent('succeeded'));
        $payment = $this->payment();
        $payment->setDetails([
            'payment_intent' => [
                'id' => 'pi_1',
                'status' => 'requires_payment_method',
            ],
        ]);
        $token = $this->token(TokenPurpose::Capture, $payment);

        $this->gateway()->execute(new Capture($token));

        $this->assertSame('succeeded', $payment->getDetails()['payment_intent']['status']);
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());
    }

    public function testShouldSaveAMethodWithoutAPayment(): void
    {
        $this->stripe
            ->willAnswer($this->setupIntent('requires_payment_method'))
            ->willAnswer($this->setupIntent('succeeded', [
                'payment_method' => $this->card(),
            ]));
        $method = $this->method();
        $token = $this->token(TokenPurpose::SavePaymentMethod, $method);

        $this->assertShowsPage($this->payum->savePaymentMethod(Request::create($token->getTargetUrl())), 'seti_1_secret_x', 'setup');
        $this->assertSame('/v1/setup_intents', $this->stripe->sent[0]['path']);
        $this->assertSame('cus_1', $this->stripe->sent[0]['params']['customer']);
        $this->assertSame('off_session', $this->stripe->sent[0]['params']['usage']);
        $this->assertKeepsNoSecret($method);

        $this->assertRedirectsToShop($this->payum->savePaymentMethod(Request::create($token->getTargetUrl())));
        $this->assertSame('pm_1', $method->getReference());
        $this->assertSame('visa', $method->getBrand());
        $this->assertSame(StoredPaymentMethodStatus::Active, $method->getStatus());
        $this->assertKeepsNoSecret($method);
    }

    public function testShouldSaveTheMethodOfACustomerWhoNeverCameBack(): void
    {
        $this->stripe
            ->willAnswer($this->setupIntent('requires_payment_method'))
            ->willAnswer($this->setupIntent('succeeded', [
                'payment_method' => $this->card(),
            ]));
        $method = $this->method();
        $this->gateway()->execute(new SavePaymentMethodCommand($this->token(TokenPurpose::SavePaymentMethod, $method)));

        $event = $this->setupIntent('succeeded', [
            'metadata' => $this->stripe->sent[0]['params']['metadata'],
        ]);

        $this->assertLessThan(300, $this->webhook('setup_intent.succeeded', $event)->getStatusCode());
        $this->assertSame('pm_1', $method->getReference());
    }

    public function testShouldAskForTheMethodAgainAfterADecline(): void
    {
        $this->stripe
            ->willAnswer($this->setupIntent('requires_payment_method'))
            ->willAnswer($this->setupIntent('requires_payment_method', [
                'last_setup_error' => [
                    'type' => 'card_error',
                    'message' => 'Your card was declined.',
                ],
            ]));
        $token = $this->token(TokenPurpose::SavePaymentMethod, $this->method());

        $this->payum->savePaymentMethod(Request::create($token->getTargetUrl()));
        $response = $this->payum->savePaymentMethod(Request::create($token->getTargetUrl()));

        $this->assertShowsPage($response, 'seti_1_secret_x', 'setup');
        $this->assertStringContainsString('Your card was declined.', (string) $response->getContent());
    }

    public function testShouldDeleteAStoredMethod(): void
    {
        $this->stripe->willAnswer($this->card());
        $method = $this->method('pm_1');

        $this->gateway()->execute(DeletePaymentMethodCommand::forMethod($method));

        $this->assertSame(['post /v1/payment_methods/pm_1/detach'], $this->calls());
        $this->assertSame(StoredPaymentMethodStatus::Revoked, $method->getStatus());
    }

    public function testShouldDeleteAMethodStripeNoLongerHas(): void
    {
        $this->stripe->willAnswer([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'message' => 'No such payment method.',
            ],
        ], 404);
        $method = $this->method('pm_1');

        $this->gateway()->execute(DeletePaymentMethodCommand::forMethod($method));

        $this->assertSame(StoredPaymentMethodStatus::Revoked, $method->getStatus());
    }

    private function storedPayment(): Payment
    {
        $payment = $this->payment($this->method('pm_1'));
        $this->payum->getStorage(Payment::class)->update($payment);

        return $payment;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function setupIntent(string $status, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'seti_1',
            'object' => 'setup_intent',
            'status' => $status,
            'customer' => 'cus_1',
            'client_secret' => 'seti_1_secret_x',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function card(): array
    {
        return [
            'id' => 'pm_1',
            'object' => 'payment_method',
            'type' => 'card',
            'card' => [
                'brand' => 'visa',
                'last4' => '4242',
                'exp_month' => 12,
                'exp_year' => 2030,
            ],
        ];
    }
}
