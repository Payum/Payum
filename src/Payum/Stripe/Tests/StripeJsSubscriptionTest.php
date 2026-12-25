<?php

declare(strict_types=1);

namespace Payum\Stripe\Tests;

use DateTimeImmutable;
use Payum\Core\Command\CancelSubscriptionCommand;
use Payum\Core\Command\CreateSubscriptionCommand;
use Payum\Core\Command\RefundCommand;
use Payum\Core\Command\SyncCommand;
use Payum\Core\Command\SyncSubscriptionCommand;
use Payum\Core\Event\SubscriptionPaymentFailed;
use Payum\Core\Event\SubscriptionPaymentSucceeded;
use Payum\Core\Exception\LogicException;
use Payum\Core\Model\BillingInterval;
use Payum\Core\Model\IntervalUnit;
use Payum\Core\Model\Payment;
use Payum\Core\Model\StoredPaymentMethod;
use Payum\Core\Model\Subscription;
use Payum\Core\Result\FailureReason;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\SubscriptionResult;
use Payum\Core\Result\SubscriptionStatus;
use Payum\Core\Security\TokenPurpose;
use Payum\Stripe\StripeSubscriptions;
use Payum\Stripe\Tests\Fixture\FakeStripe;
use Payum\Stripe\Tests\Fixture\StripeJsTestCase;
use Stripe\Invoice;
use Stripe\Subscription as StripeSubscription;
use Symfony\Component\HttpFoundation\Request;

final class StripeJsSubscriptionTest extends StripeJsTestCase
{
    private const PERIOD_END = 1800000000;

    /**
     * @var array<string, string>
     */
    private array $metadata = [];

    public function testShouldPayTheFirstInvoiceOnThePage(): void
    {
        $this->stripe
            ->willAnswer($this->stripeSubscription('incomplete'))
            ->willAnswer($this->invoice('open', 'requires_payment_method'));
        $method = $this->method();
        $subscription = $this->subscription($method);
        $token = $this->token(TokenPurpose::CreateSubscription, $subscription);

        $response = $this->payum->subscribe(Request::create($token->getTargetUrl()));

        $this->assertShowsPage($response, 'pi_1_secret_x');
        $sent = $this->stripe->sent[0]['params'];
        $this->assertSame('cus_1', $sent['customer']);
        $this->assertSame([[
            'price' => 'price_1',
        ]], $sent['items']);
        $this->assertSame('default_incomplete', $sent['payment_behavior']);
        $this->assertSame('on_subscription', $sent['payment_settings']['save_default_payment_method']);
        $this->assertSame(SubscriptionStatus::Pending, $subscription->getStatus());
        $this->assertKeepsNoSecret($subscription);

        $this->stripe
            ->willAnswer($this->stripeSubscription('active', [
                'default_payment_method' => $this->card(),
            ]))
            ->willAnswer($this->invoice('paid', 'succeeded'));

        $this->assertRedirectsToShop($this->payum->subscribe(Request::create($token->getTargetUrl())));
        $this->assertSame(SubscriptionStatus::Active, $subscription->getStatus());
        $this->assertSame('sub_1', $subscription->getReference());
        $this->assertSame(self::PERIOD_END, $subscription->getCurrentPeriodEnd()?->getTimestamp());
        $this->assertSame('pm_1', $method->getReference());
    }

    public function testShouldShowTheDeclineOfTheFirstInvoice(): void
    {
        $this->stripe
            ->willAnswer($this->stripeSubscription('incomplete'))
            ->willAnswer($this->invoice('open', 'requires_payment_method'));
        $token = $this->token(TokenPurpose::CreateSubscription, $this->subscription($this->method()));
        $this->payum->subscribe(Request::create($token->getTargetUrl()));

        $this->stripe
            ->willAnswer($this->stripeSubscription('incomplete'))
            ->willAnswer($this->invoice('open', 'requires_payment_method', [], [
                'last_payment_error' => [
                    'type' => 'card_error',
                    'message' => 'Your card was declined.',
                ],
            ]));
        $response = $this->payum->subscribe(Request::create($token->getTargetUrl()));

        $this->assertShowsPage($response, 'pi_1_secret_x');
        $this->assertStringContainsString('Your card was declined.', (string) $response->getContent());
    }

    public function testShouldStartOverWhenTheFirstInvoiceExpired(): void
    {
        $subscription = $this->subscription($this->method());
        $subscription->setDetails([
            'subscription' => 'sub_old',
        ]);
        $this->stripe
            ->willAnswer($this->stripeSubscription('incomplete_expired', [
                'id' => 'sub_old',
            ]))
            ->willAnswer($this->stripeSubscription('incomplete'))
            ->willAnswer($this->invoice('open', 'requires_payment_method'));
        $token = $this->token(TokenPurpose::CreateSubscription, $subscription);

        $this->assertShowsPage($this->payum->subscribe(Request::create($token->getTargetUrl())), 'pi_1_secret_x');
        $this->assertSame('sub_1', $subscription->getDetails()['subscription']);
    }

    public function testShouldChargeAStoredMethodAndCreateThePrice(): void
    {
        $this->stripe
            ->willAnswer([
                'id' => 'price_new',
                'object' => 'price',
            ])
            ->willAnswer($this->stripeSubscription('active'))
            ->willAnswer($this->invoice('paid', 'succeeded'));
        $subscription = $this->subscription($this->method('pm_1'), null);

        $result = $this->gateway()->execute(CreateSubscriptionCommand::forSubscription($subscription, idempotencyKey: 'key-1'));

        $this->assertInstanceOf(SubscriptionResult::class, $result);
        $this->assertSame(SubscriptionStatus::Active, $subscription->getStatus());
        $this->assertTrue($result->renewal()?->isFirst);
        $this->assertSame('in_1', $result->renewal()->transactionId);
        $this->assertSame('/v1/prices', $this->stripe->sent[0]['path']);
        $this->assertSame([
            'interval' => 'month',
            'interval_count' => 3,
        ], $this->stripe->sent[0]['params']['recurring']);
        $this->assertSame('Coffee', $this->stripe->sent[0]['params']['product_data']['name']);
        $this->assertContains('Idempotency-Key: key-1-price', $this->stripe->sent[0]['headers']);
        $this->assertSame('price_new', $this->stripe->sent[1]['params']['items'][0]['price']);
        $this->assertSame('pm_1', $this->stripe->sent[1]['params']['default_payment_method']);
        $this->assertSame('error_if_incomplete', $this->stripe->sent[1]['params']['payment_behavior']);
        $this->assertContains('Idempotency-Key: key-1', $this->stripe->sent[1]['headers']);
    }

    public function testShouldReportADeclinedStoredMethod(): void
    {
        $this->stripe->willDecline('card_declined', 'insufficient_funds');

        $result = $this->gateway()->execute(CreateSubscriptionCommand::forSubscription($this->subscription($this->method('pm_1'))));

        $this->assertSame(FailureReason::InsufficientFunds, $result->failure?->reason);
    }

    public function testShouldTakeAMethodForATrialAndUseItAfterwards(): void
    {
        $setup = [
            'id' => 'seti_1',
            'object' => 'setup_intent',
            'status' => 'requires_payment_method',
            'customer' => 'cus_1',
            'client_secret' => 'seti_1_secret_x',
        ];
        $this->stripe
            ->willAnswer($this->stripeSubscription('trialing', [
                'pending_setup_intent' => $setup,
            ]))
            ->willAnswer($setup);
        $method = $this->method();
        $subscription = $this->subscription($method);
        $subscription->setStartAt(new DateTimeImmutable('+14 days'));
        $token = $this->token(TokenPurpose::CreateSubscription, $subscription);

        $this->assertShowsPage($this->payum->subscribe(Request::create($token->getTargetUrl())), 'seti_1_secret_x', 'setup');
        $this->assertSame($subscription->getStartAt()?->getTimestamp(), $this->stripe->sent[0]['params']['trial_end']);
        $this->assertSame($this->stripe->sent[0]['params']['metadata'], $this->stripe->sent[1]['params']['metadata']);
        $this->assertKeepsNoSecret($subscription);

        $this->stripe
            ->willAnswer($this->stripeSubscription('trialing'))
            ->willAnswer([
                'status' => 'succeeded',
                'payment_method' => $this->card(),
            ] + $setup)
            ->willAnswer($this->stripeSubscription('trialing', [
                'default_payment_method' => $this->card(),
            ]))
            ->willAnswer($this->invoice('paid', 'succeeded', [
                'amount_paid' => 0,
            ]));

        $this->assertRedirectsToShop($this->payum->subscribe(Request::create($token->getTargetUrl())));
        $this->assertSame('pm_1', $this->stripe->sent[4]['params']['default_payment_method']);
        $this->assertSame(SubscriptionStatus::Trialing, $subscription->getStatus());
        $this->assertSame('pm_1', $method->getReference());
    }

    public function testShouldRefuseWhatStripeCannotDo(): void
    {
        $subscription = $this->subscription($this->method('pm_1'));
        $subscription->setCycles(12);

        $result = $this->gateway()->execute(CreateSubscriptionCommand::forSubscription($subscription));

        $this->assertSame(FailureReason::Configuration, $result->failure?->reason);
        $this->assertSame([], $this->stripe->sent);
    }

    public function testShouldCancelAtOnce(): void
    {
        $subscription = $this->activeSubscription();
        $this->stripe->willAnswer($this->stripeSubscription('canceled', [
            'canceled_at' => 1700000000,
        ]));

        $this->gateway()->execute(CancelSubscriptionCommand::forSubscription($subscription));

        $this->assertSame(['delete /v1/subscriptions/sub_1'], $this->calls());
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->getStatus());
        $this->assertSame(1700000000, $subscription->getCanceledAt()?->getTimestamp());
    }

    public function testShouldCancelAtTheEndOfThePeriod(): void
    {
        $subscription = $this->activeSubscription();
        $this->stripe->willAnswer($this->stripeSubscription('active', [
            'cancel_at_period_end' => true,
            'canceled_at' => 1700000000,
        ]));

        $this->gateway()->execute(CancelSubscriptionCommand::forSubscription($subscription, atPeriodEnd: true));

        $this->assertSame(['post /v1/subscriptions/sub_1'], $this->calls());
        $this->assertSame('true', $this->stripe->sent[0]['params']['cancel_at_period_end']);
        $this->assertSame(SubscriptionStatus::Active, $subscription->getStatus());
        $this->assertSame(self::PERIOD_END, $subscription->getCancelAt()?->getTimestamp());
        $this->assertNull($subscription->getCanceledAt());
    }

    public function testShouldCancelWhatIsCanceledAlready(): void
    {
        $subscription = $this->activeSubscription();
        $this->stripe
            ->willAnswer([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'resource_missing',
                    'message' => 'No such subscription.',
                ],
            ], 404)
            ->willAnswer($this->stripeSubscription('canceled'));

        $this->gateway()->execute(CancelSubscriptionCommand::forSubscription($subscription));

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->getStatus());
    }

    public function testShouldSync(): void
    {
        $subscription = $this->activeSubscription();
        $this->stripe->willAnswer($this->stripeSubscription('past_due'));

        $this->gateway()->execute(SyncSubscriptionCommand::forSubscription($subscription));

        $this->assertSame(SubscriptionStatus::PastDue, $subscription->getStatus());
    }

    /**
     * @dataProvider provideInvoices
     *
     * @param array<string, mixed> $overrides
     */
    public function testShouldReadTheRenewalOfAnInvoice(string $status, string $intent, array $overrides, PaymentStatus $expected, bool $isFirst): void
    {
        $renewal = StripeSubscriptions::renewal(Invoice::constructFrom($this->invoice($status, $intent, $overrides)));

        $this->assertSame($expected, $renewal?->status);
        $this->assertSame($isFirst, $renewal->isFirst);
        $this->assertSame('500', $renewal->amount->getAmount());
        $this->assertSame('EUR', $renewal->amount->getCurrency()->getCode());
        $this->assertSame(self::PERIOD_END, $renewal->periodEnd?->getTimestamp());
        $this->assertSame(PaymentStatus::Failed === $expected, null !== $renewal->failure);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, PaymentStatus, bool}>
     */
    public static function provideInvoices(): iterable
    {
        yield 'first' => ['paid', 'succeeded', [], PaymentStatus::Captured, true];
        yield 'renewal' => ['paid', 'succeeded', [
            'billing_reason' => 'subscription_cycle',
        ], PaymentStatus::Captured, false];
        yield 'declined' => ['open', 'requires_payment_method', [
            'billing_reason' => 'subscription_cycle',
        ], PaymentStatus::Failed, false];
        yield 'processing' => ['open', 'processing', [], PaymentStatus::Pending, true];
    }

    public function testShouldRecordARenewalFromAWebhook(): void
    {
        $subscription = $this->activeSubscription();
        $invoice = $this->invoice('paid', 'succeeded', [
            'id' => 'in_2',
            'billing_reason' => 'subscription_cycle',
        ]);
        $this->stripe->willAnswer($invoice)->willAnswer($this->stripeSubscription('active'));

        $response = $this->webhook('invoice.paid', $this->withReference($invoice));

        $this->assertLessThan(300, $response->getStatusCode());
        $this->assertSame(['get /v1/invoices/in_2', 'get /v1/subscriptions/sub_1'], $this->calls());
        $event = $this->lastEvent(SubscriptionPaymentSucceeded::class);
        $this->assertFalse($event->isFirst);
        $this->assertSame($subscription, $event->subscription);
        $this->assertSame(500, $event->payment->getTotalAmount());
        $this->assertSame(self::PERIOD_END, $subscription->getCurrentPeriodEnd()?->getTimestamp());
    }

    public function testShouldRecordAFailedRenewalFromAWebhook(): void
    {
        $subscription = $this->activeSubscription();
        $invoice = $this->invoice('open', 'requires_payment_method', [
            'id' => 'in_2',
            'billing_reason' => 'subscription_cycle',
        ]);
        $this->stripe->willAnswer($invoice)->willAnswer($this->stripeSubscription('past_due'));

        $this->webhook('invoice.payment_failed', $this->withReference($invoice));

        $this->assertFalse($this->lastEvent(SubscriptionPaymentFailed::class)->isFirst);
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->getStatus());
    }

    public function testShouldRefundTheFirstCharge(): void
    {
        $this->activeSubscription();
        $payment = $this->recorded('in_1');
        $this->assertKeepsNoSecret($payment);

        $this->stripe->willAnswer($this->refund(500))->willAnswer($this->paidIntent(500));
        $result = $this->gateway()->execute(RefundCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Refunded, $result->status);
        $this->assertSame(PaymentStatus::Refunded, $payment->getStatus());
        $this->assertSame('pi_1', $this->stripe->sent[0]['params']['payment_intent']);
    }

    public function testShouldRefundAFirstChargeReportedByAWebhook(): void
    {
        $this->stripe
            ->willAnswer($this->stripeSubscription('incomplete'))
            ->willAnswer($this->invoice('open', 'processing'));
        $this->gateway()->execute(CreateSubscriptionCommand::forSubscription($this->subscription($this->method('pm_1'))));
        $this->metadata = $this->stripe->sent[0]['params']['metadata'];
        $invoice = $this->invoice('paid', 'succeeded', [], [
            'id' => 'pi_4',
        ]);
        $this->stripe->willAnswer($invoice)->willAnswer($this->stripeSubscription('active'));
        $this->webhook('invoice.paid', $this->withReference($invoice));
        $this->assertTrue($this->lastEvent(SubscriptionPaymentSucceeded::class)->isFirst);
        $payment = $this->recorded('in_1');

        $this->stripe->willAnswer($this->refund(500))->willAnswer($this->paidIntent(500, 'pi_4'));
        $this->gateway()->execute(RefundCommand::forPayment($payment));

        $this->assertSame('pi_4', $this->refundedIntent());
        $this->assertSame(PaymentStatus::Refunded, $payment->getStatus());
    }

    public function testShouldRefundPartOfARenewal(): void
    {
        $payment = $this->renewed();

        $this->stripe->willAnswer($this->refund(200))->willAnswer($this->paidIntent(200));
        $this->gateway()->execute(RefundCommand::forPayment($payment, 200));

        $this->assertSame(200, $this->stripe->sent[0]['params']['amount']);
        $this->assertSame('pi_2', $this->stripe->sent[0]['params']['payment_intent']);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->getStatus());
    }

    public function testShouldSyncARenewal(): void
    {
        $payment = $this->renewed();
        $this->stripe->willAnswer($this->paidIntent())->willAnswer($this->paidIntent(500));

        $this->gateway()->execute(SyncCommand::forPayment($payment));
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());

        $this->gateway()->execute(SyncCommand::forPayment($payment));
        $this->assertSame(PaymentStatus::Refunded, $payment->getStatus());
    }

    public function testAnUnpaidRenewalShouldStayFailedWhenItIsSynced(): void
    {
        $this->activeSubscription();
        $this->invoiceWebhook('invoice.payment_failed', 'open', 'requires_payment_method');
        $payment = $this->recorded('in_2');
        $this->stripe->willAnswer(FakeStripe::intent('requires_payment_method', [
            'id' => 'pi_2',
        ]));

        $this->gateway()->execute(SyncCommand::forPayment($payment));

        $this->assertSame(PaymentStatus::Failed, $payment->getStatus());
    }

    public function testShouldRefundARenewalPaidByARetry(): void
    {
        $this->activeSubscription();
        $this->invoiceWebhook('invoice.payment_failed', 'open', 'requires_payment_method');
        $this->assertSame(PaymentStatus::Failed, $this->recorded('in_2')->getStatus());

        $this->invoiceWebhook('invoice.paid', 'paid', 'succeeded', 'pi_3');
        $payment = $this->recorded('in_2');
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());

        $this->stripe->willAnswer($this->refund(500))->willAnswer($this->paidIntent(500, 'pi_3'));
        $this->gateway()->execute(RefundCommand::forPayment($payment));

        $this->assertSame('pi_3', $this->refundedIntent());
        $this->assertSame(PaymentStatus::Refunded, $payment->getStatus());
    }

    public function testARedeliveredInvoiceShouldNotUndoARefund(): void
    {
        $payment = $this->renewed();
        $this->stripe->willAnswer($this->refund(500))->willAnswer($this->paidIntent(500));
        $this->gateway()->execute(RefundCommand::forPayment($payment));
        $this->payum->getStorage(Payment::class)->update($payment);
        $details = $payment->getDetails();

        $this->invoiceWebhook('invoice.paid', 'paid', 'succeeded');

        $payment = $this->recorded('in_2');
        $this->assertSame(PaymentStatus::Refunded, $payment->getStatus());
        $this->assertSame($details, $payment->getDetails());
    }

    public function testShouldRecordARefundMadeInTheDashboard(): void
    {
        $this->renewed();
        $this->stripe->willAnswer($this->paidIntent(500));

        $this->webhook('charge.refunded', FakeStripe::charge([
            'payment_intent' => 'pi_2',
            'metadata' => [],
        ]));

        $this->assertSame(PaymentStatus::Refunded, $this->recorded('in_2')->getStatus());
    }

    public function testShouldFollowADisputeOverARenewal(): void
    {
        $this->renewed();
        $announced = $this->countSucceeded();
        $dispute = [
            'id' => 'dp_1',
            'object' => 'dispute',
            'payment_intent' => 'pi_2',
            'metadata' => [],
        ];
        $intent = $this->paidIntent(charge: [
            'disputed' => true,
        ]);

        $this->stripe->willAnswer($intent);
        $this->webhook('charge.dispute.created', $dispute + [
            'status' => 'needs_response',
        ]);
        $this->assertSame(PaymentStatus::Disputed, $this->recorded('in_2')->getStatus());

        $this->stripe->willAnswer($intent);
        $this->webhook('charge.dispute.closed', $dispute + [
            'status' => 'won',
        ]);
        $this->assertSame(PaymentStatus::Captured, $this->recorded('in_2')->getStatus());
        $this->assertSame($announced, $this->countSucceeded());
    }

    /**
     * @dataProvider provideEventsAboutTheCharge
     *
     * @param array<string, mixed> $object
     */
    public function testShouldLeaveHowARenewalWentToItsInvoice(string $type, array $object): void
    {
        $this->activeSubscription();
        $this->invoiceWebhook('invoice.payment_failed', 'open', 'requires_payment_method');
        $this->stripe->sent = [];

        $response = $this->webhook($type, $object);

        $this->assertLessThan(300, $response->getStatusCode());
        $this->assertSame([], $this->stripe->sent);
        $this->assertSame(PaymentStatus::Failed, $this->recorded('in_2')->getStatus());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideEventsAboutTheCharge(): iterable
    {
        yield 'intent' => ['payment_intent.succeeded', FakeStripe::intent('succeeded', [
            'id' => 'pi_2',
        ])];
        yield 'charge' => ['charge.succeeded', FakeStripe::charge([
            'payment_intent' => 'pi_2',
        ])];
    }

    /**
     * @dataProvider provideInvoicesWithoutACharge
     *
     * @param list<array<string, mixed>> $payments
     */
    public function testShouldRefuseToRefundAnInvoicePaidWithoutACharge(array $payments): void
    {
        $this->activeSubscription();
        $this->invoiceWebhook('invoice.payment_failed', 'open', 'requires_payment_method');
        $invoice = $this->invoice('paid', 'canceled', [
            'id' => 'in_2',
            'billing_reason' => 'subscription_cycle',
            'payments' => [
                'object' => 'list',
                'data' => $payments,
            ],
        ]);
        $this->stripe->willAnswer($invoice)->willAnswer($this->stripeSubscription('active'));
        $this->webhook('invoice.paid', $this->withReference($invoice));
        $payment = $this->recorded('in_2');

        $this->gateway()->execute(SyncCommand::forPayment($payment));
        $this->assertSame(PaymentStatus::Captured, $payment->getStatus());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the invoice in_2 was paid without a Stripe charge');

        $this->gateway()->execute(RefundCommand::forPayment($payment));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function provideInvoicesWithoutACharge(): iterable
    {
        yield 'no payment' => [[]];
        yield 'an intent nobody paid' => [[[
            'id' => 'inpay_1',
            'object' => 'invoice_payment',
            'is_default' => true,
            'payment' => [
                'type' => 'payment_intent',
                'payment_intent' => FakeStripe::intent('canceled'),
            ],
        ]]];
    }

    public function testShouldRecordAnEndedSubscriptionFromAWebhook(): void
    {
        $subscription = $this->activeSubscription();
        $this->stripe->willAnswer($this->stripeSubscription('canceled'));

        $this->webhook('customer.subscription.deleted', $this->withReference($this->stripeSubscription('canceled')));

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->getStatus());
    }

    public function testShouldIgnoreTheWebhookOfAnotherSubscription(): void
    {
        $subscription = $this->activeSubscription();

        $this->webhook('customer.subscription.updated', $this->withReference($this->stripeSubscription('canceled', [
            'id' => 'sub_old',
        ])));

        $this->assertSame([], $this->stripe->sent);
        $this->assertSame(SubscriptionStatus::Active, $subscription->getStatus());
    }

    public function testShouldIgnoreASubscriptionPayumDidNotMake(): void
    {
        $response = $this->webhook('customer.subscription.updated', $this->stripeSubscription('active', [
            'id' => 'sub_foreign',
        ]));

        $this->assertLessThan(300, $response->getStatusCode());
        $this->assertSame([], $this->stripe->sent);
    }

    /**
     * @dataProvider provideStatuses
     */
    public function testShouldMapEveryStatus(string $status, SubscriptionStatus $expected): void
    {
        $this->assertSame($expected, StripeSubscriptions::details(StripeSubscription::constructFrom($this->stripeSubscription($status)))->status);
    }

    /**
     * @return iterable<string, array{string, SubscriptionStatus}>
     */
    public static function provideStatuses(): iterable
    {
        yield 'incomplete' => ['incomplete', SubscriptionStatus::Pending];
        yield 'incomplete_expired' => ['incomplete_expired', SubscriptionStatus::Canceled];
        yield 'trialing' => ['trialing', SubscriptionStatus::Trialing];
        yield 'active' => ['active', SubscriptionStatus::Active];
        yield 'past_due' => ['past_due', SubscriptionStatus::PastDue];
        yield 'unpaid' => ['unpaid', SubscriptionStatus::PastDue];
        yield 'paused' => ['paused', SubscriptionStatus::Paused];
        yield 'canceled' => ['canceled', SubscriptionStatus::Canceled];
        yield 'new at Stripe' => ['hibernating', SubscriptionStatus::Unknown];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function lastEvent(string $class): object
    {
        $found = null;

        foreach ($this->events as $event) {
            $found = $event instanceof $class ? $event : $found;
        }

        $this->assertInstanceOf($class, $found);

        return $found;
    }

    private function countSucceeded(): int
    {
        return count(array_filter($this->events, static fn (object $event): bool => $event instanceof SubscriptionPaymentSucceeded));
    }

    private function refundedIntent(): ?string
    {
        foreach ($this->stripe->sent as $sent) {
            if ('/v1/refunds' === $sent['path']) {
                return $sent['params']['payment_intent'];
            }
        }

        return null;
    }

    private function renewed(): Payment
    {
        $this->activeSubscription();
        $this->invoiceWebhook('invoice.paid', 'paid', 'succeeded');
        $this->stripe->sent = [];

        return $this->recorded('in_2');
    }

    private function invoiceWebhook(string $type, string $status, string $intentStatus, string $intentId = 'pi_2'): void
    {
        $invoice = $this->invoice($status, $intentStatus, [
            'id' => 'in_2',
            'billing_reason' => 'subscription_cycle',
        ], [
            'id' => $intentId,
        ]);
        $this->stripe->willAnswer($invoice)->willAnswer($this->stripeSubscription('active'));
        $this->webhook($type, $this->withReference($invoice));
    }

    /**
     * Read back from the storage, as an application would.
     */
    private function recorded(string $invoiceId): Payment
    {
        $payment = $this->payum->getStorage(Payment::class)->find($invoiceId);
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    /**
     * @param array<string, mixed> $charge
     *
     * @return array<string, mixed>
     */
    private function paidIntent(int $refunded = 0, string $id = 'pi_2', array $charge = []): array
    {
        return FakeStripe::intent('succeeded', [
            'id' => $id,
            'amount' => 500,
            'amount_received' => 500,
            'latest_charge' => FakeStripe::charge($charge + [
                'amount' => 500,
                'amount_refunded' => $refunded,
                'refunded' => 500 === $refunded,
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function refund(int $amount): array
    {
        return [
            'id' => 're_1',
            'object' => 'refund',
            'status' => 'succeeded',
            'amount' => $amount,
        ];
    }

    private function subscription(StoredPaymentMethod $method, ?string $plan = 'price_1'): Subscription
    {
        $subscription = new Subscription();
        $subscription->setGatewayName('stripe_js');
        $subscription->setCustomer($method->getCustomer());
        $subscription->setStoredPaymentMethod($method);
        $subscription->setPlanReference($plan);
        $subscription->setTotalAmount(500);
        $subscription->setCurrencyCode('EUR');
        $subscription->setInterval(new BillingInterval(IntervalUnit::Month, 3));
        $subscription->setDescription('Coffee');
        $this->payum->getStorage(Subscription::class)->update($subscription);

        return $subscription;
    }

    /**
     * Created through the gateway, so that webhooks find it by the reference that was recorded for it.
     */
    private function activeSubscription(): Subscription
    {
        $subscription = $this->subscription($this->method('pm_1'));
        $this->stripe
            ->willAnswer($this->stripeSubscription('active'))
            ->willAnswer($this->invoice('paid', 'succeeded'));
        $this->gateway()->execute(CreateSubscriptionCommand::forSubscription($subscription));
        $this->metadata = $this->stripe->sent[0]['params']['metadata'];
        $this->stripe->sent = [];

        return $subscription;
    }

    /**
     * @param array<string, mixed> $object
     *
     * @return array<string, mixed>
     */
    private function withReference(array $object): array
    {
        if ('invoice' === $object['object']) {
            $object['parent']['subscription_details']['metadata'] = $this->metadata;
        } else {
            $object['metadata'] = $this->metadata;
        }

        return $object;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function stripeSubscription(string $status, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'sub_1',
            'object' => 'subscription',
            'status' => $status,
            'customer' => 'cus_1',
            'latest_invoice' => 'in_1',
            'default_payment_method' => null,
            'pending_setup_intent' => null,
            'cancel_at' => null,
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_1',
                    'object' => 'subscription_item',
                    'current_period_end' => self::PERIOD_END,
                ]],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $intent
     *
     * @return array<string, mixed>
     */
    private function invoice(string $status, string $intentStatus, array $overrides = [], array $intent = []): array
    {
        return $overrides + [
            'id' => 'in_1',
            'object' => 'invoice',
            'status' => $status,
            'billing_reason' => 'subscription_create',
            'currency' => 'eur',
            'amount_due' => 500,
            'amount_paid' => 'paid' === $status ? 500 : 0,
            'confirmation_secret' => 'open' === $status ? [
                'type' => 'payment_intent',
                'client_secret' => 'pi_1_secret_x',
            ] : null,
            'parent' => [
                'type' => 'subscription_details',
                'subscription_details' => [
                    'subscription' => 'sub_1',
                    'metadata' => [],
                ],
            ],
            'payments' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'inpay_1',
                    'object' => 'invoice_payment',
                    'is_default' => true,
                    'payment' => [
                        'type' => 'payment_intent',
                        'payment_intent' => FakeStripe::intent($intentStatus, $intent + [
                            'amount' => 500,
                            'amount_received' => 'succeeded' === $intentStatus ? 500 : 0,
                            'latest_charge' => 'ch_1',
                        ]),
                    ],
                ]],
            ],
            'lines' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'il_1',
                    'object' => 'line_item',
                    'period' => [
                        'start' => 1700000000,
                        'end' => self::PERIOD_END,
                    ],
                ]],
            ],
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
