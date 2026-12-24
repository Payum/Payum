<?php

declare(strict_types=1);

namespace Payum\Core\Handler;

use Closure;
use Money\Money;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Command\CancelCommand;
use Payum\Core\Command\CancelSubscriptionCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\ChargeReason;
use Payum\Core\Command\CommandInterface;
use Payum\Core\Command\CreateSubscriptionCommand;
use Payum\Core\Command\DeletePaymentMethodCommand;
use Payum\Core\Command\HasAmount;
use Payum\Core\Command\Initiator;
use Payum\Core\Command\PaymentMethod;
use Payum\Core\Command\PayoutCommand;
use Payum\Core\Command\RefundCommand;
use Payum\Core\Command\SavePaymentMethodCommand;
use Payum\Core\Exception\LogicException;
use Payum\Core\Gateway as Executor;
use Payum\Core\Gateway\GatewayInterface;
use Payum\Core\Middleware\SubjectIdentity;
use Payum\Core\Model\CustomerAwareInterface;
use Payum\Core\Model\CustomerInterface;
use Payum\Core\Model\PaymentInterface;
use Payum\Core\Model\PayoutInterface;
use Payum\Core\Model\StatusAwareInterface;
use Payum\Core\Model\StoredPaymentMethodAwareInterface;
use Payum\Core\Model\StoredPaymentMethodInterface;
use Payum\Core\Model\SubjectInterface;
use Payum\Core\Model\SubscriptionInterface;
use Payum\Core\Model\SubscriptionPaymentInterface;
use Payum\Core\Money\Amount;
use Payum\Core\Reference\MerchantReference;
use Payum\Core\Reference\ReferenceIndexInterface;
use Payum\Core\Registry\StorageRegistryInterface;
use Payum\Core\Result\PaymentStatus;
use Payum\Core\Result\Result;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Security\TokenIssuerInterface;
use Payum\Core\Security\TokenPurpose;
use Payum\Core\Storage\IdentityInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Everything about *this one execution*.
 *
 * The dividing line is lifetime, and holding it is what stops this becoming a service locator:
 *
 *   constructor  -- lives as long as the gateway: api, config, storage, renderer, logger
 *   Context      -- lives for this execution only: payment, token, HTTP request, PSP state
 *
 * The HTTP request is the clearest case. It is request-scoped, so injecting it into a container singleton
 * is where DI setups usually go wrong; passing it here sidesteps that entirely.
 *
 * Not to be confused with {@see \Payum\Core\Extension\Context}, which belongs to the v1 extension
 * mechanism and is typed to actions and replies.
 */
final class Context
{
    /**
     * @var ArrayObject<string, mixed>|null
     */
    private ?ArrayObject $state = null;

    private ?TokenInterface $mintedNotifyToken = null;

    /**
     * @param CommandInterface<Result> $command
     * @param SubjectInterface|(Closure(): ?SubjectInterface)|null $subject a closure is called once, when the subject is
     *                                                                   first asked for
     * @param list<self> $previous the enclosing executions, when a handler dispatches a sub-command
     * @param StorageRegistryInterface<object>|null $storages
     * @param IdentityInterface|null $resolvedIdentity the stored subject a webhook named, loaded through $subject
     */
    public function __construct(
        private readonly Executor $executor,
        private readonly CommandInterface $command,
        private readonly GatewayInterface $gateway,
        private readonly ServerRequestInterface $httpRequest,
        private readonly TokenIssuerInterface $tokens,
        private SubjectInterface|Closure|null $subject = null,
        private readonly ?TokenInterface $token = null,
        private readonly array $previous = [],
        private readonly ?string $gatewayName = null,
        private readonly ?ReferenceIndexInterface $references = null,
        private readonly ?StorageRegistryInterface $storages = null,
        private readonly ?IdentityInterface $resolvedIdentity = null,
    ) {
    }

    /**
     * How much this execution is for: what the command asked for, or the subject's full amount when it
     * asked for nothing.
     *
     * This is the one a handler wants. Reading $command->amount instead gets a partial capture right and
     * a full one wrong, because a full one carries no amount at all.
     *
     * Null when the subject names no currency, which for a command that gave no amount either means there
     * is nothing to work out.
     */
    public function amount(): ?Money
    {
        $subject = Amount::of($this->subject());

        if (! $this->command instanceof HasAmount) {
            return $subject;
        }

        return $this->command->money($subject?->getCurrency()) ?? $subject;
    }

    /**
     * @return CommandInterface<Result>
     */
    public function command(): CommandInterface
    {
        return $this->command;
    }

    /**
     * Dispatches a sub-command on the gateway currently executing.
     *
     * The v1 counterpart is GatewayAwareTrait::$gateway->execute(). Sub-dispatches push onto the same
     * stack, which is what {@see self::previous()} exposes. The executor itself is deliberately not
     * exposed: a handler has no business holding the thing that is presently calling it.
     *
     * Returns Result rather than the command's own result type. Narrowing to CaptureResult and friends
     * needs the PHPStan extension on Gateway::execute(), which lands with the executor.
     *
     * @param CommandInterface<Result> $command
     */
    public function execute(CommandInterface $command): Result
    {
        return $this->executor->execute($command);
    }

    /**
     * The gateway currently executing
     */
    public function gateway(): GatewayInterface
    {
        return $this->gateway;
    }

    /**
     * The inbound request, as PSR-7.
     *
     * Replaces v1's GetHttpRequest sub-request and its $_REQUEST-shaped array. A handler reads query
     * parameters here to tell "the customer just came back from the PSP" from "the customer is starting".
     */
    public function httpRequest(): ServerRequestInterface
    {
        return $this->httpRequest;
    }

    /**
     * The key the caller gave so that a retry cannot repeat the operation, for a handler to send to a PSP
     * that accepts one. Null when the caller gave none, and always null for a sync or a notify.
     */
    public function idempotencyKey(): ?string
    {
        $command = $this->command;

        return match (true) {
            $command instanceof CaptureCommand,
            $command instanceof AuthorizeCommand,
            $command instanceof RefundCommand,
            $command instanceof CancelCommand,
            $command instanceof PayoutCommand,
            $command instanceof SavePaymentMethodCommand,
            $command instanceof DeletePaymentMethodCommand,
            $command instanceof CreateSubscriptionCommand,
            $command instanceof CancelSubscriptionCommand => $command->idempotencyKey,
            default => null,
        };
    }

    /**
     * The state to write back, or null when the handler never touched it.
     *
     * Deliberately the ArrayObject rather than toUnsafeArray(): a SensitiveValue must stay wrapped on
     * its way into storage.
     *
     * @internal for the executor
     *
     * @return ArrayObject<string, mixed>|null
     */
    public function pendingState(): ?ArrayObject
    {
        return $this->state;
    }

    /**
     * What this command is operating on, whatever it is. Handlers normally want one of the narrower
     * accessors below.
     */
    public function subject(): ?SubjectInterface
    {
        if ($this->subject instanceof Closure) {
            $this->subject = ($this->subject)();
        }

        return $this->subject;
    }

    /**
     * Null when the subject is not a payment, which is the case for a payout.
     */
    public function payment(): ?PaymentInterface
    {
        $subject = $this->subject();

        return $subject instanceof PaymentInterface ? $subject : null;
    }

    /**
     * Null when the subject is not a payout.
     */
    public function payout(): ?PayoutInterface
    {
        $subject = $this->subject();

        return $subject instanceof PayoutInterface ? $subject : null;
    }

    /**
     * The executions enclosing this one, outermost first. Empty at the top level.
     *
     * This is the *same-request* answer to "what did the previous command return". The cross-request
     * answer is {@see self::state()}: results from an earlier HTTP request are not in memory, and the
     * only thing that survives is what was persisted.
     *
     * @return list<self>
     */
    public function previous(): array
    {
        return $this->previous;
    }

    /**
     * The PSP state carried across requests -- v1's "details" array, unchanged.
     *
     * This is what makes a re-entrant capture work: phase one writes the PSP's token here, core persists
     * it onto the payment, and phase two reads it back on the next HTTP request to know where it left off.
     *
     * Kept as ArrayObject rather than a plain array for four reasons, in order of how much they matter:
     *
     *   1. toUnsafeArray() unwraps SensitiveValue, so card data stays wrapped in storage and logs and is
     *      unwrapped only when it is actually sent to the PSP. A plain array loses that silently.
     *   2. It is an object, so $context->state()['TOKEN'] = 'x' is visible to core with no write-back
     *      call that a handler could forget on one branch.
     *   3. offsetGet() returns null for a missing key instead of warning, so `if (! $state['TOKEN'])`
     *      needs no isset -- which is what lets a v1 action body port across as a copy-paste.
     *   4. defaults(), validateNotEmpty(), getArray() and replace() are already used throughout the
     *      existing actions.
     *
     * Transitional. A later pass adds state(StripeState::class) returning a typed per-gateway object
     * hydrated from these same details, so both shapes coexist and a gateway opts in per handler.
     *
     * @return ArrayObject<string, mixed>
     */
    public function state(): ArrayObject
    {
        $subject = $this->subject();

        if (! $subject instanceof SubjectInterface) {
            throw new LogicException('There is nothing in this context to read state from.');
        }

        // Cached, so every call within one execution mutates the same instance. Core writes it back onto
        // the payment after the handler returns -- inline for now, PersistStateMiddleware later.
        return $this->state ??= ArrayObject::ensureArrayObject($subject->getDetails());
    }

    /**
     * The capture token, when this execution came in over HTTP.
     *
     * Its target URL is the URL the customer is on right now, which is what a redirect gateway hands the
     * PSP as its return URL -- that is precisely how the same command comes back for its second phase.
     */
    public function token(): ?TokenInterface
    {
        return $this->token;
    }

    public function customer(): ?CustomerInterface
    {
        $subject = $this->subject();

        return match (true) {
            $subject instanceof CustomerInterface => $subject,
            $subject instanceof CustomerAwareInterface => $subject->getCustomer(),
            default => null,
        };
    }

    public function subscription(): ?SubscriptionInterface
    {
        $subject = $this->subject();

        return match (true) {
            $subject instanceof SubscriptionInterface => $subject,
            $subject instanceof SubscriptionPaymentInterface => $subject->getSubscription(),
            default => null,
        };
    }

    public function storedPaymentMethod(): ?StoredPaymentMethodInterface
    {
        $subject = $this->subject();

        return match (true) {
            $subject instanceof StoredPaymentMethodInterface => $subject,
            $subject instanceof StoredPaymentMethodAwareInterface => $subject->getStoredPaymentMethod(),
            default => null,
        };
    }

    /**
     * How a charge on a stored payment method is classified for the card networks. Null when there is no
     * stored method, or the command neither charges nor saves one, which includes a command that brings
     * another method to charge.
     */
    public function storedCredential(): ?StoredCredential
    {
        $method = $this->storedPaymentMethod();
        $command = $this->command;

        if (! $method instanceof StoredPaymentMethodInterface) {
            return null;
        }

        $initiator = $this->token instanceof TokenInterface || $command->token() instanceof TokenInterface ? Initiator::Customer : Initiator::Merchant;

        if ($command instanceof SavePaymentMethodCommand) {
            return new StoredCredential($initiator, ChargeReason::Unscheduled, true, $method->getNetworkTransactionId());
        }

        if (! ($command instanceof CaptureCommand || $command instanceof AuthorizeCommand)) {
            return null;
        }

        if ($command->paymentMethod instanceof PaymentMethod) {
            if (null !== $method->getReference()) {
                return null;
            }

            $initiator = Initiator::Customer;
        }

        $subject = $this->subject();

        // Capturing an authorization settles a charge that already happened, so no new credential use.
        if ($command instanceof CaptureCommand && $subject instanceof StatusAwareInterface && PaymentStatus::Authorized === $subject->getStatus()) {
            return null;
        }

        return new StoredCredential(
            $command->initiator ?? $initiator,
            $command->reason ?? ($this->subscription() instanceof SubscriptionInterface ? ChargeReason::Recurring : ChargeReason::Unscheduled),
            null === $method->getReference(),
            $method->getNetworkTransactionId(),
        );
    }

    /**
     * Whether core loaded the subject itself, from the token or from what a webhook named, rather than
     * the caller handing it over. Core saves only what it loaded.
     */
    public function isSubjectLoadedByCore(): bool
    {
        return $this->token instanceof TokenInterface || $this->resolvedIdentity instanceof IdentityInterface;
    }

    /**
     * The stored subject a token-less webhook named, known before the subject itself is loaded.
     */
    public function resolvedIdentity(): ?IdentityInterface
    {
        return $this->resolvedIdentity;
    }

    /**
     * Mints tokens, for gateways that need a notify URL or a second hop.
     *
     * Replaces v1's GenericTokenFactoryAwareInterface / GenericTokenFactoryExtension pair.
     */
    public function tokens(): TokenIssuerInterface
    {
        return $this->tokens;
    }

    /**
     * The name this gateway is registered under, which every token the factory mints needs.
     *
     * Null for a gateway assembled by hand rather than through PayumBuilder.
     */
    public function gatewayName(): ?string
    {
        return $this->gatewayName;
    }

    /**
     * A long-lived token whose URL the PSP posts to when something happens.
     *
     * Points at this execution's subject, or at the gateway alone when there is none.
     *
     * @throws LogicException when the gateway is registered under no name
     */
    public function notifyToken(): TokenInterface
    {
        if (null === $this->gatewayName) {
            throw new LogicException(
                'This gateway is not registered under a name, so a notify token has nothing to name as its gateway. Register it with PayumBuilder::registerGateway().'
            );
        }

        return $this->mintedNotifyToken ??= $this->tokens->create(TokenPurpose::Notify, $this->gatewayName, $this->subject());
    }

    /**
     * The URL to hand a PSP that takes a notification address per payment.
     *
     * Minted once for this execution. Reusing it across requests is the gateway's own business: keep it
     * in {@see self::state()} and mint only when it is absent, or a customer who retries gets a second
     * token row.
     *
     * @throws LogicException when the gateway is registered under no name
     */
    public function notifyUrl(): string
    {
        return $this->notifyToken()->getTargetUrl();
    }

    /**
     * A stable reference for this execution's subject, to send to the PSP as metadata so that a webhook
     * carrying it finds its way back to the subject.
     *
     * @throws LogicException when the subject has not been saved yet
     */
    public function merchantReference(): string
    {
        if (! $this->references instanceof ReferenceIndexInterface) {
            throw new LogicException('This gateway has no reference index to record the merchant reference in.');
        }

        if (null === $this->gatewayName) {
            throw new LogicException(
                'This gateway is not registered under a name, so a merchant reference cannot be recorded against it. Register it with PayumBuilder::registerGateway().'
            );
        }

        $identity = SubjectIdentity::identityOf($this->subject(), $this->storages)
            ?? throw new LogicException('The subject has no identity to build a reference from; save the subject before dispatching.');
        $reference = MerchantReference::of($identity);

        $this->references->record(MerchantReference::NAMESPACE, $reference, $this->gatewayName, $identity);

        return $reference;
    }
}
