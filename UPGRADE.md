# Upgrades

## 2.0.0

* Dropped support for PHP 7.x
* Twig 1.x is no longer supported
* Symfony 4.4 and 5.x are no longer supported. The Symfony components Payum works with are tested on
  `^6.4 || ^7.0 || ^8.0`.
  * `ContainerAwareCoreGatewayFactory`, `ContainerAwareRegistry` and `CoreGatewayFactoryBuilder` in
    `Payum\Core\Bridge\Symfony` no longer implement Symfony's `ContainerAwareInterface`, which Symfony 7
    removed. They keep their `setContainer()` method, so call it yourself (or with a `calls` entry) if you
    relied on the interface to have the container set.
  * The `Payum\Core\Bridge\Symfony\Validator\Constraints\CreditCardDate` constraint takes `min`,
    `minMessage` and `invalidMessage` as named arguments too: `new CreditCardDate(min: 'today')`. An
    options array still works.
* Doctrine ORM `^2.14 || ^3.0` and DBAL `^3.0 || ^4.0` are supported. DBAL 2 and ORM before 2.14 are not.
  * The token mapping (`Token.orm.xml`) stores `details` in an `object` column, a type DBAL 4 removed. On
    DBAL 4, call `Payum\Core\Bridge\Doctrine\Types\DbalObjectType::register()` before creating the entity
    manager, or with DoctrineBundle add `object: Payum\Core\Bridge\Doctrine\Types\DbalObjectType` under
    `doctrine.dbal.types`. It reads and writes the same serialized format, so **no database migration** is
    needed. Nothing changes on DBAL 3.
  * Optionally, token details can be stored as JSON instead of serialized PHP: extend
    `Payum\Core\Bridge\Doctrine\Migrations\AbstractTokenDetailsToJsonMigration` and register
    `Payum\Core\Bridge\Doctrine\EventListener\StoreTokenDetailsAsJson`. See
    [docs/storages.md](docs/storages.md#storing-token-details-as-json).
  * The `factory_name` column of the gateway config mapping (`GatewayConfig.orm.xml`) is nullable, because
    a config stored for a 2.x gateway has no factory. Generate a migration if your schema is managed by
    Doctrine; an attribute override you added to make it nullable can be removed.
  * ORM 3 has no annotation mapping. Map your own entities that extend Payum's models with attributes or
    XML; Payum's shipped mappings are XML and work on both majors.
* `Payum\Core\Action\GetCurrencyAction` uses alcohol/iso4217 by default. Its one constructor argument is now
  an optional `Money\Currencies`, which it falls back to for a code ISO 4217 does not list.
* Monetary values are expressed as [`moneyphp/money`](https://moneyphp.org) objects. See
  [docs/money.md](docs/money.md). Nothing is removed, so an application using integers keeps working:
  * `CaptureCommand`, `AuthorizeCommand` and `RefundCommand` take a `Money\Money` as well as an int, and
    answer `money()` alongside the `$amount` they already had.
  * `CaptureResult`, `AuthorizeResult`, `RefundResult` and `PayoutResult` take a `Money` as well as an int
    and expose `capturedMoney`, `authorizedMoney`, `refundedMoney` and `paidOutMoney` alongside their
    integer counterparts. Reporting a `Money` fills in both.
  * A handler should read `Payum\Core\Handler\Context::amount()` rather than `$command->amount`. A full
    capture carries no amount on the command at all, so the command alone is not enough to charge from.
  * `Payum\Core\Model\Payment` and `Payout` implement `Payum\Core\Model\MoneyAwareInterface`, mapping
    `getMoney()`/`setMoney()` over the `totalAmount` and `currencyCode` they already store. **No database
    or Doctrine mapping changes.** Your own entity opts in by implementing the same interface;
    `Payum\Core\Money\Amount` reads and writes an amount on a model either way.
  * `PaymentInterface::getTotalAmount()` and `getCurrencyCode()` are documented as nullable, which they
    always were in practice. This is a docblock change; static analysis may report new possible nulls.
* A `Money\Currencies` service decides how many decimal places a currency has, with `Money\MoneyFormatter`
  and `Money\MoneyParser` defined against it. It covers ISO 4217 and moneyphp's crypto list; register your
  own with `PayumBuilder::addGlobalService(Currencies::class, ...)` to add a currency neither lists.
  `Payum\Core\Request\GetCurrency` reads from it too, so an unported 1.x gateway benefits.
* The convert actions of PayPal Express Checkout, Pro Checkout and Masspay, Sofort and Authorize.Net AIM
  put an exact decimal **string** in the details array where they used to put a float divided by
  `10 ** exp`. The value sent to the PSP is unchanged for a two-decimal currency, correct for the others,
  and always carries the currency's full number of decimal places. Code reading those details and doing
  arithmetic on them should cast, or read the payment instead.
* Support for Propel storage has been removed
* The `Payum\Core\Bridge\Guzzle\HttpClient` and `Payum\Core\Bridge\Guzzle\HttpClientFactory` classes have been removed
* The signatures in `src/Payum/Core/Registry/GatewayRegistryInterface.php` has been changed to add strict types.
  * Any custom class implementing this interface should update their signature. The new signatures are:
    * `public function getGateway(string $name): GatewayInterface;`
    * `public function getGateways(): array;`
* The `Payum\Core\ApiAwareInterface` and `Payum\Core\ApiAwareTrait` has been deprecated. Inject the required API in the action's constructor instead.
* The `payum.api` config has been deprecated.
* The HttpClient has been replaced with a PSR-18 HTTP Client
  * The `httplug.message_factory` config option is deprecated. Use `payum.http_message_factory` instead
  * The `httplug.stream_factory` config option is deprecated. Use `payum.http_stream_factory` instead
  * `payum/core` no longer requires the abandoned `php-http/message-factory`, nor `php-http/message`. The two
    `httplug.*` factory keys above now return the PSR-17 `RequestFactoryInterface` and `StreamFactoryInterface`,
    unless `php-http/message-factory` is installed, in which case they return HTTPlug factories as before.
    A 1.x gateway whose `Api` type-hints `Http\Message\MessageFactory` or `Http\Message\StreamFactory`
    needs them: run `composer require php-http/message-factory php-http/message`
  * The `httplug.client` is deprecated. Use `payum.http_client` instead
  * The `Payum\Core\Bridge\Httplug\HttplugClient::send` method is deprecated and will be removed in 3.0. Use `Payum\Core\Bridge\Httplug\HttplugClient::sendRequest` instead
  * The `Payum\Core\Bridge\Httplug\HttplugClient` is deprecated and will be removed in 3.0. Use PSR-18 HTTP Client instead
  * The `payum.http_client` config option will return an instance of `Psr\Http\Client\ClientInterface` in a future version.
    * Change all type-hints from `Payum\Core\HttpClientInterface` or `Payum\Core\Bridge\Httplug\HttplugClient` to `Psr\Http\Client\ClientInterface`
  * A `Payum\Core\HttpClientInterface` you set as `payum.http_client` on a 1.x-style gateway config keeps working: it is wrapped in `Payum\Core\Legacy\Psr18HttpClient`, which the shipped gateways accept as a PSR-18 client. That wrapper is deprecated and removed in 3.0; set a `Psr\Http\Client\ClientInterface` instead
* Gateways are now built with a dependency injection container (php-di). See [docs/di](docs/di/README.md).
  * A gateway factory should implement `Payum\Core\DI\ContainerConfiguration` and define its services in
    `configureContainer()`, its actions in `getActions()` and its extensions in `getExtensions()`.
  * `Payum\Core\GatewayFactoryInterface::create()` and `createConfig()`, `Payum\Core\GatewayFactory::populateConfig()`
    and the `payum.action.*` / `payum.extension.*` config options are deprecated. A gateway factory which does not
    implement `Payum\Core\DI\ContainerConfiguration` still works, but triggers a deprecation naming the factory.
  * Building a gateway from such a factory reports the factory and nothing core does on its behalf: the
    `httplug.*` keys, `HttplugClient` and the `ArrayObject` service it resolves, its own
    `payum.api.http_client`, and its own `build*()` methods stay quiet. What the factory does itself still
    reports: each `payum.api.*` key it sets, by name, each `build*()` method it overrides, and each
    `ApiAwareInterface` action it registers.
  * `Payum\Core\Bridge\Spl\ArrayObject` as a service is deprecated. Type-hint `Psr\Container\ContainerInterface` instead.
  * An application can hand its own PSR-11 container to `Payum\Core\PayumBuilder::setGlobalContainer()`, or register
    single services with `Payum\Core\PayumBuilder::addGlobalService()`. Implement
    `Payum\Core\DI\ListableContainerInterface` on your container to have its services autowired into gateway actions.
* The whole `Payum\Core\Bridge\Symfony` namespace is deprecated. Every message now names the class in
  `payum/payum-bundle` that replaces it — the same relative path under `Payum\Bundle\PayumBundle`.
* The 1.x request, reply and action surface is deprecated in favour of commands, handlers, results and
  middleware. Everything still works in 2.0 and goes in 3.0; see
  [Migrating a gateway from 1.x](docs/gateways/migrating-from-v1.md) for the whole map, and
  [Deprecated APIs](docs/di/migration-guide.md#deprecated-apis) for the table.
  * Every 1.x request passed to `Gateway::execute()` emits a deprecation the first time its class is
    seen, carrying the replacement its own `@deprecated` names. That covers the requests an application
    dispatches (`Capture`, `GetHumanStatus`, …) and the ones a gateway's actions dispatch at their own
    gateway (`GetHttpRequest`, `Convert`, its own API requests, …). A request with no replacement of its
    own is answered with "port the action that dispatches it to a handler".
  * The seven operation requests — `Capture`, `Authorize`, `Refund`, `Cancel`, `Sync`, `Payout` and
    `Notify` — name the command that means the same thing. A gateway still built from actions takes
    commands once wrapped with `Payum\Core\Legacy\LegacyGatewayAdapter::wrap()`. Dispatching a request at
    a gateway that has moved to handlers still works: it is translated, run through the handler, and
    answered the way 1.x expects.
  * A reply emits a deprecation the first time an action throws one of its class, naming the action and
    the `NextAction` that replaces it.
  * The `Payum\Core\Action` classes, the extensions a middleware replaces and the generic token factory
    interfaces carry a `@deprecated` only. Core wires them into every gateway itself, so a notice would
    reach applications that use none of them. A class of yours that extends or implements one is reported
    by static analysis and by Symfony's `DebugClassLoader`.
  * `Convert` has no replacement. A handler builds the PSP's payload from the payment itself. If you
    registered your own `Convert` action to add fields such as an invoice number, write them onto the
    payment's details before dispatching instead.
  * `Payum\Core\Request\Generic` and `Payum\Core\Action\ActionInterface` are **not** deprecated: every
    third-party gateway extends them. Neither are `Payum\Core\Extension\ExtensionInterface`,
    `ExtensionCollection` and `Extension\Context`: your own extensions keep running, for commands too.
    Only the extensions core ships that a middleware now does the job of are deprecated.
* Webhooks are handled by a command. `Payum::notify()` dispatches `Payum\Core\Command\NotifyCommand`
  against a gateway built from handlers, and falls back to `Payum\Core\Request\Notify` for one that
  still ships actions, so nothing needs changing to keep working.
  * A gateway porting its `NotifyAction` implements `Payum\Core\Handler\NotifyHandlerInterface`. The
    signature check goes in `verify()`; the rest goes in `handle()`, which is given the
    `Payum\Core\Handler\WebhookEvent` that `verify()` returned.
  * A `Payum\Core\Reply\HttpResponse` the action used to throw becomes a
    `Payum\Core\Result\Acknowledgement` on the returned `Payum\Core\Result\NotifyResult`. Returning none
    answers 204.
  * `Payum\Core\Gateway\Capability::Webhooks` is derived from shipping a notify handler. A gateway
    declaring it through `DeclaresCapabilities` still works.
* The 1.x information requests a gateway dispatches to core are answered from the services 2.0 injects.
  This buys you time rather than a destination: the way forward is still to port the action to a handler,
  where the same information arrives on `Payum\Core\Handler\Context` with nothing to dispatch. Until then
  nothing needs registering, and the request objects are filled in exactly as before.
  * `Payum\Core\Bridge\PlainPhp\Action\GetHttpRequestAction` is deprecated — stop registering it, core
    answers `GetHttpRequest` on its own. It now reads the container's
    `Psr\Http\Message\ServerRequestInterface` rather than `$_GET` / `$_REQUEST` / `php://input`, so
    registering your framework's request with `PayumBuilder::addGlobalService()` is enough for every
    unported action to see it. `GetHttpRequest::$request` is the merge of the query and the parsed body,
    which is what `$_REQUEST` held; `$headers` is now populated on the plain-PHP path, keyed as PSR-7
    keys them. A ported action reads `Context::httpRequest()` and dispatches nothing.
  * `Payum\Core\Bridge\Twig\Action\RenderTemplateAction` is deprecated — stop registering it, core
    answers `RenderTemplate` on its own, through `Payum\Core\Template\RendererInterface`. The layout is
    the renderer's, so `PayumBuilder::setLayout()` and template overrides now apply to unported actions
    too. A ported action names its template by returning a
    `Payum\Core\Result\NextAction\RenderTemplate` result, which the same renderer resolves.
  * A handler is given its token on `Context::token()` rather than dispatching `GetToken`.
  * `ObtainCreditCard` is unchanged: it stays with the framework integration for 2.0. An application without
    one can add `Payum\Core\Action\ObtainCreditCardAction` to a gateway, which shows
    [Payum's card form](docs/working-with-sensitive-information.md#use-payums-card-form).
* The current time is read through a PSR-20 clock. `Psr\Clock\ClockInterface` is registered in the global
  container as a `Payum\Core\Clock\SystemClock`; register any other implementation with
  `PayumBuilder::addGlobalService(ClockInterface::class, $clock)` — or from your own global container — and
  every time read follows it, which is what lets a test freeze expiry at a fixed instant.
  * `Payum\Sofort\Action\StatusAction` takes the clock as its first constructor argument. It defaults to a
    system clock, so `new StatusAction()` keeps working.
* The payment lifecycle is announced as PSR-14 events — `Payum\Core\Event\CommandDispatched`,
  `HandlerResolved`, `WebhookReceived`, `StatusChanged`, `ResultReturned`, `FailureRaised` and
  `CommandFailed`, all extending `Payum\Core\Event\Event`. See [docs/events.md](docs/events.md).
  * `Psr\EventDispatcher\EventDispatcherInterface` is registered in the global container as a
    `Payum\Core\Event\NullEventDispatcher`, so nothing is dispatched anywhere until you register your own
    with `PayumBuilder::addGlobalService(EventDispatcherInterface::class, $dispatcher)`. Symfony's
    `event_dispatcher` satisfies PSR-14 as it stands.
  * Events are dispatched for commands only. A gateway still built from 1.x actions announces nothing;
    `Payum\Core\Bridge\Symfony\Extension\EventDispatcherExtension` remains what covers that, deprecated
    along with the rest of the action mechanism.
  * `Payum\Core\Middleware\RecordPaymentStatusMiddleware` takes an optional
    `Psr\EventDispatcher\EventDispatcherInterface` as its one constructor argument, which is what
    dispatches `StatusChanged`. It defaults to the no-op dispatcher, so `new RecordPaymentStatusMiddleware()`
    keeps working.
* `Payum\Core\Result\PaymentStatus` is the 2.0 status. Besides the 1.x statuses it has
  `PartiallyCaptured`, `PartiallyRefunded`, `Disputed` and `ChargedBack`. A 1.x `GetHumanStatus` answered
  from a recorded status reads the partial ones as captured and refunded, and `Disputed` and `ChargedBack`
  as unknown. Write any `match` over `PaymentStatus` with a `default` arm, because the set can grow.
* The `stripe_direct` factory is registered by `PayumBuilder`, so `addGateway()` takes `'factory' =>
  'stripe_direct'` without `addGatewayFactory()`. It also turns the card a customer types in into a token,
  which 1.x failed to do. If you registered `CreateTokenForCreditCardAction` yourself to work around that,
  remove it.
* `Payum\Stripe\StripeDirectGatewayFactory` is deprecated and removed in 3.0. Register the gateway with a
  config object. Payments the old factory made can still be refunded and synced, and are never charged again.

  ```php
  // Before
  $builder->addGateway('stripe', [
      'factory' => 'stripe_direct',
      'publishable_key' => 'pk_…',
      'secret_key' => 'sk_…',
  ]);

  // After
  $builder->registerGateway('stripe', new StripeDirectConfig(
      publishableKey: 'pk_…',
      secretKey: 'sk_…',
      webhookSecret: 'whsec_…',
  ));
  ```

  | 1.x option | `StripeDirectConfig` |
  | --- | --- |
  | `publishable_key` | `publishableKey` |
  | `secret_key` | `secretKey` |
  | none | `webhookSecret`, optional: the signing secret of your webhook endpoint |
  | none | `cardForm`, optional: `true` shows Payum's card form when there is nothing to charge. See [Raw capture](docs/stripe/raw-capture.md) first |

  * The new gateway charges through PaymentIntents, so a card can need 3-D Secure. The customer comes back
    to the capture URL, which `Payum::capture()` handles.
  * A `CreditCard` that carries only a token, which 1.x used for a Stripe customer id, is not charged. Link
    the payment to a [stored payment method](docs/stored-payment-methods.md) instead.
  * Capture a payment that 1.x authorized but did not capture in the Stripe Dashboard, then sync it.
* Tokens are minted for a purpose: `Payum\Core\Security\TokenIssuerInterface::create(TokenPurpose $purpose,
  string $gatewayName, ?object $subject = null, ?string $afterPath = null, array $afterParameters = [],
  ?string $finalPath = null, array $finalParameters = [])`, with `Payum\Core\Security\TokenPurpose` naming
  `Authorize`, `Capture`, `Refund`, `Payout` or `Notify`. Stored tokens, `TokenInterface` and your Doctrine
  mappings are unchanged.
  * When the after path is itself a Payum operation, such as authorizing and then capturing, pass a
    `$finalPath` for where that operation sends the customer. Without it, the operation has nowhere to
    redirect and `Payum::capture()` throws a `LogicException` naming the token. The deprecated
    `create*Token()` methods accept the same two trailing arguments without declaring them, so a 1.x
    subclass or implementation of `GenericTokenFactoryInterface` keeps working unchanged.
  * Replace `$payum->getTokenFactory()->createCaptureToken($gateway, $payment, 'done.php')` with
    `$payum->getTokenIssuer()->create(TokenPurpose::Capture, $gateway, $payment, 'done.php')`, and the same
    for the other `create*Token()` methods. `Payum::getTokenFactory()` is deprecated and removed in 3.0.
  * `Payum\Core\Security\GenericTokenFactoryInterface`, `GenericTokenFactoryAwareInterface`,
    `GenericTokenFactoryAwareTrait` and `Payum\Core\Extension\GenericTokenFactoryExtension` are deprecated
    and removed in 3.0. A handler mints tokens with `Payum\Core\Handler\Context::tokens()`. 1.x actions
    using them keep working through 2.x.
  * `GenericTokenFactory` implements both interfaces, so `setGenericTokenFactory()` and
    `setGenericTokenFactoryPaths()` keep configuring the tokens both APIs mint. A generic token factory of
    your own that does not implement `TokenIssuerInterface` keeps working too: `create()` is answered by its
    `create*Token()` methods. To take over 2.0 token creation on its own, register a `TokenIssuerInterface` in the
    global container. 1.x actions keep using the generic token factory.
  * `TokenInterface` now extends `Payum\Core\Security\PaymentGrantInterface`: the hash, gateway name and
    details, without the URLs. Type-hint the grant where a URL is of no use, such as in a client with no
    browser.
* Tokens are verified from a PSR-7 request. `Payum\Core\Security\HttpRequestVerifierInterface::verify()`
  takes a `Psr\Http\Message\ServerRequestInterface` and checks the token against that request's URI.
  `Payum\Core\Security\HttpRequestVerifier` implements it without reading any PHP global.
  * Replace `$payum->getHttpRequestVerifier()->verify($_REQUEST)` with
    `$payum->getHttpRequestVerifier()->verify($serverRequest)`, for instance
    `GuzzleHttp\Psr7\ServerRequest::fromGlobals()`. Passing an array to
    `Payum\Core\Bridge\PlainPhp\Security\HttpRequestVerifier::verify()` is deprecated and removed in 3.0.
  * That class, still the default, now checks an HttpFoundation request against the request's own URI
    instead of `$_SERVER['REQUEST_URI']`.
  * A verifier of your own must accept a `ServerRequestInterface`. Extending
    `Payum\Core\Security\HttpRequestVerifier` gives you that.
* `Payum\Core\Model\CreditCard` no longer fills its protected `$number`, `$holder`, `$securityCode` and
  `$expireAt` properties, so `serialize()` and `var_export()` leave the card out. They are always `null`
  and are removed in 3.0. A subclass or Doctrine mapping that reads them must use the getters instead.
* `Payum\Core\Model\Payment` has three new properties, `protected ?CustomerInterface $customer`,
  `protected ?StoredPaymentMethodInterface $storedPaymentMethod` and
  `protected ?SubscriptionInterface $subscription`, with `getCustomer()`, `setCustomer()`,
  `getStoredPaymentMethod()`, `setStoredPaymentMethod()`, `getSubscription()` and `setSubscription()` typed
  the same way. A subclass that already
  declares one of those names no longer loads unless its declaration is compatible. Rename yours, or:
  * declare the property with exactly the parent's type, or drop your declaration and keep only its mapping;
  * implement `Payum\Core\Model\CustomerInterface` on your own customer class, such as a `User` entity.
    A getter may then return it (`getCustomer(): ?User`), but a setter must still accept
    `?CustomerInterface`.
* [stripe] `Payum\Stripe\StripeJsGatewayFactory` is deprecated and removed in 3.0. Register a
  `Payum\Stripe\StripeJsConfig` instead:

  ```php
  // before
  $builder->addGateway('stripe_js', [
      'factory' => 'stripe_js',
      'publishable_key' => $publishableKey,
      'secret_key' => $secretKey,
  ]);

  // after
  $builder->registerGateway('stripe_js', new StripeJsConfig($publishableKey, $secretKey, $webhookSecret));
  ```

  * `publishable_key` becomes `publishableKey` and `secret_key` becomes `secretKey`. `webhookSecret` is new:
    the signing secret of the webhook you add in the Stripe Dashboard.
  * The page is a new template, `@PayumStripe/payment_element.html.twig`. An override of
    `obtain_js_token.html.twig` is not used by the new gateway, and neither is `payum.template.obtain_token`.
  * Payments hold a PaymentIntent under `payment_intent` in their details instead of a charge. Payments the
    factory completed keep their status and can be refunded. Capture payments it only authorized before you
    switch.
  * Replace `local.save_card` and `local.customer.plan` in the details with a `StoredPaymentMethod` and a
    `Subscription`. See `docs/stripe/store-card-and-use-later.md` and `docs/stripe/subscription-billing.md`.
* `Payum\Stripe\StripeCheckoutGatewayFactory` is deprecated and removed in 3.0. Register the 2.x gateway instead,
  under the same name:

  ```php
  // before
  $builder->addGateway('stripe', [
      'factory' => 'stripe_checkout',
      'publishable_key' => $publishableKey,
      'secret_key' => $secretKey,
  ]);

  // after
  $builder->registerGateway('stripe', new StripeCheckoutConfig($publishableKey, $secretKey, $webhookSecret));
  ```

  | Factory option | `StripeCheckoutConfig` argument |
  | :--- | :--- |
  | `publishable_key` | `publishableKey` |
  | `secret_key` | `secretKey` |
  | none | `webhookSecret`, optional, needed to receive webhooks |
  | `payum.template.obtain_token` | none, the customer pays on a page Stripe hosts |

  * The customer leaves your site to pay and comes back to the capture URL. Send it to the browser as you do for
    any gateway that redirects.
  * The details of a new payment hold `checkout_session` and `payment_intent` in place of the fields of a Stripe
    charge. Read the payment's status rather than its details.
  * Payments made by the factory's gateway keep their status and can be refunded, and are never charged again.
  * The gateway takes payment models only. A `Capture` with a plain details array, as in 1.x custom purchases,
    still needs the factory.
  * `payum.action.*` options and a `Convert` action of your own do nothing on the new gateway. `local.save_card`
    and a credit card token are replaced by [stored payment methods](docs/stored-payment-methods.md).

## 1.5.0

* Dropped PHP 5.x support
* Dropped Symfony 2.x support
* Dropped Omnipay v2 support, Added v3 though
* Updated league/uri from 4 to v5
* Updated phpunit

## 1.3.0

* [http-client] When you update to Payum 1.3.0 the installation will fail because you need to install a client implementation. If you choose php-http/guzzle6-adapter everything will work exactly as before.
* Api constructor's arguments are not optional any more.
* [gateway-factory] Option 'guzzle.client' was removed.
* [security] A new method `createPayoutToken` was added to `GenericTokenFactoryInterface` interface.
* [request] New methods `isPayedout` and `markPayedout` were added to `GetStatusInterface` request.

## 1.2.0

* [stripe] Stripe api version updated to 2.0 - 3.x. You'll have to update any custom actions that use the Stripe api directly.

## 1.0

* Php required version is 5.5
* [be2bill] `Api::getOnsiteUrl` method is renamed to `Api::getOffsiteUrl`
* [be2bill] `Api` methods are returing array instead of Response
* [http-client] kriswallsmith/buzz http client was replaced with PSR7 compatible guzzlehttp/guzzle.

## 0.15 to never

Libraries and extension dependencies are not required now. You must install them if you need.
This make sense for:
* "Authorizenet.NET"
* "PayPal REST API"
* "Klarna Checkout"
* "Klarna Invoice"
* "Stripe"
* "Payex"

## 0.14 to 0.15

* [order] The method getCreditCard was added to `OrderInterface` interface.
* [klarna-checkout] `CreateOrderAction` and `UpdateOrderAction` do not do fetch any more.
* `Payment` class deprecated and will be removed in 0.15. Use `Gateway`.
* `PaymentInterface` interface deprecated and will be removed in 0.15. Use `GatewayInterface`.
* `PaymentFactoryInterface` interface deprecated and will be removed in 0.15. Use `GatewayFactoryInterface`.
* `PaymentFactory` class deprecated and will be removed in 0.15. Use `GatewayFactory`.
* `PaymentAwareInterface` interface deprecated and will be removed in 0.15. Use `GatewayAwareInterface`.
* `PaymentFactoryRegistryInterface` interface deprecated and will be removed in 0.15. Use `GatewayFactoryRegistryInterface`.
* Use `GatewayFactoryRegistryInterface::getGatewayFactory` method instead of `PaymentRegistryInterface::getPaymentFactory`.
* Use `GatewayFactoryRegistryInterface::getGatewayFactories` method instead of `PaymentRegistryInterface::getPaymentFactories`.
* `PaymentRegistryInterface` interface deprecated and will be removed in 0.15. Use `GatewayRegistryInterface`.
* Use `GatewayRegistryInterface::getGateway` method instead of `PaymentRegistryInterface::getPayment`.
* Use `GatewayRegistryInterface::getGateways` method instead of `PaymentRegistryInterface::getPayments`.
* `PaymentConfigInterface` interface deprecated and will be removed in 0.15. Use `GatewayConfigInterface`.
* `PaymentConfig` class deprecated and will be removed in 0.15. Use `GatewayConfig`.
* `PaymentConfig::getPaymentName` and related property renamed to `GatewayConfig::getGatewayName`. 
* `Order` class deprecated and will be removed in 0.15. Use `Payment`.
* `OrderInterface` interface deprecated and will be removed in 0.15. Use `PaymentInterface`.
* `Payum\AuthorizeNet\Aim\PaymentFactory` renamed to `AuthorizeNetAimGatewayFactory`.
* `Payum\Core\Bridge\Symfony\Form\Type\PaymentConfigType` renamed to `GatewayConfigType`.
* `Payum\Core\Bridge\Symfony\Form\Type\PaymentFactoriesChoiceType` renamed to `GatewayFactoriesChoiceType`.
* [doctrine] PaymentConfig::paymentName property renamed to `gatewayName`. **You have to migrate your database**.
* [doctrine] Token::paymentName property renamed to `gatewayName`. **You have to migrate your database**.
* [doctrine] Order renamed to `Payment`. Database schema was changed. **You have to migrate your database**.
* [doctrine] The `currencyDigitsAfterDecimalPoint` property removed from ORM\ODM schema.
* [propel] PaymentConfig::paymentName property renamed to `gatewayName`. **You have to migrate your database**.
* [propel] Token::paymentName property renamed to `gatewayName`. **You have to migrate your database**.
* [propel] Order renamed to `Payment`. Database schema was changed. **You have to migrate your database**.
* [propel] The `currencyDigitsAfterDecimalPoint` property removed from schema.
* [be2bill] Method `Api::prepareOnsitePayment` was renamed to `Api::prepareOffsitePayment`.
* [action] Action `CaptureOrderAction` was renamed to `CapturePaymentAction`.
* [action] Actions `FillOrderDetailsAction` removed. Use `ConvertPaymentAction` ones instead.
* [request] Request `FillOrderDetails` removed. Use `Convert` one instead.
* [model] The method `PaymentInterface::getCurrencyDigitsAfterDecimalPoint` was removed. Use `GetCurrency::getIso4217` request method to get same info.
* [storage] `StorageInterface::findBy` returned value is changed. It was a model or null now it is always an array.
* [extension] The method `ExtensionInterface::onReply` was removed. Use `ExtensionInterface::onPostExecute` and check whether context contains reply or not.
* [extension] The method `ExtensionInterface::onException` was removed. Use `ExtensionInterface::onPostExecute` and check whether context contains exception or not.
* [extension] The method `ExtensionInterface::onPreExecute` signature was changed. Now it takes instance of `Context`.
* [extension] The method `ExtensionInterface::onExecute` signature was changed. Now it takes instance of `Context`.
* [extension] The method `ExtensionInterface::onPostExecute` signature was changed. Now it takes instance of `Context`.

## 0.13 to 0.14

* [registry] `PaymentRegistryInterface::getDefaultPaymentName` method was removed.
* [registry] `PaymentRegistryInterface::getPayment` the argument `name` is always required.
* [registry] `AbstractRegistry::__construct` third `$defaultPayment` argument was removed.
* [storage] A new method `StorageInterface::findBy` was added.

## 0.12 to 0.13

* [request] `markSuspended` method added to `GetStatusInterface` interface. 
* [omnipay-bridge] Omnipay bridge is not shipped with `payum\payum` code any more. Install it separatly by requiring `payum/omnipay-bridge` package.
* [paypal-pro] Remove `PaymentDetails` class.
* [paypal-pro] Remove `Request` and `Response` classes. Use ones from Buzz.
* [paypal-pro] Remove `trxtype` option from api.
* [paypal-pro] Rename `Api::doPayment` to `Api::doSale`. Change the first argument now it is array and the method returns array too.
* [be2bill] `Api` constructor arguments order was changed. Second argument `options` is now first, and the client now is second and optional.
* [paypal-ipn] `Api` constructor arguments order was changed. Second argument `options` is now first, and the client now is second and optional.
* [paypal-pro] `Api` constructor arguments order was changed. Second argument `options` is now first, and the client now is second and optional.
* [payment] Method `PaymentInterface::addApi` was removed from interface, still available in `Payment` class.
* [payment] Method `PaymentInterface::addAction` was removed from interface, still available in `Payment` class.
* [payment] Method `PaymentInterface::addExtension` was removed from interface, still available in `Payment` class.
* [storage] Method `StorageInterface::createModel` was renamed to `create`.
* [storage] Method `StorageInterface::supportModel` was renamed to `support`.
* [storage] Method `StorageInterface::updateModel` was renamed to `update`.
* [storage] Method `StorageInterface::deleteModel` was renamed to `delete`.
* [storage] Method `StorageInterface::findModelById` was renamed to `find`.
* [storage] Method `StorageInterface::getIdentificator` was renamed to `identify`.
* [storage] Method `StorageInterface::findByIdentificator` was removed. Use `find` method instead.
* [storage] Class `Identificator` was deprecated. Use `Identity` instead.
* [factory] Payment factories were changed significantly. Now they implements `PaymentFactoryInterface` and therefor have to accept only array of options as first argument.
* [be2bill] Action `CaptureOnsiteAction` was renamed to `CaptureOffsiteAction`.
* [be2bill] Factory `OnsitePaymentFactory` was renamed to `OffsitePaymentFactory`.
* [be2bill] Factory `PaymentFactory` was renamed to `DirectPaymentFactory`.
* [stripe] Factory `PaymentFactory` was splitted into two: `JsPaymentFactory` and `CheckoutPaymentFactory`.


## 0.11 to 0.12

* [refund] `createRefundToken` was added to `AbstractGenericTokenFactory`.
* [request] `BaseModelAware` request was renamed to `Generic`.
* [request] `SecuredInterface` allows to return a null on `getToken` method call.
* [request] `SecuredAuthorize` request was removed. The removed logic is now in `Authorize` request, so use it.
* [request] `SecuredNotify` request was removed. The removed logic is now in `Notify` request, so use it.
* [request] `SecuredCapture` request was removed. The removed logic is now in `Capture` request, so use it.
* [request] `Notify` request does not contains `notification` array any more. You have to execute `$this->payment->execute($httpRequest = new GetHttpRequest);`.
* [request] `GetHumanStatus::STATUS_SUCCESS` was removed. Use `STATUS_CAPTURED` from the same class.
* [request] `GetHumanStatus::markSuccess` method was removed. Use `markCaptured` from the same class.
* [request] `GetHumanStatus::isSuccess` method was removed. Use `isCaptured` from the same class.
* [request] `GetBinaryStatus::STATUS_SUCCESS` was removed. Use `STATUS_CAPTURED` from the same class.
* [request] `GetBinaryStatus::markSuccess` method was removed. Use `markCaptured` from the same class.
* [request] `GetBinaryStatus::isSuccess` method was removed. Use `isCaptured` from the same class.
* [request] `SecuredInterface` was moved to `Security` namespace and renamed to `TokenAggregateInterface`.
* [request] `ModelAwareInterface` was moved to `Model` namespace and split into two: `ModelAwareInterface` and `ModelAggregateInterface`.
* [bridge][symfony] Minimum required version is `2.3`.
* [action] `ExecuteSameRequestWithModelDetailsAction` does sub execute even for empty details.
* [offline] `Payum\Offline\Constains::STATUS_SUCCESS` was removed. Use `STATUS_CAPTURED` from the same class.
* [klarna-checkout] `GlobalStateSafeConnector` was removed use `Config` instead.
* [klarna-checkout] `CaptureAction` was renamed to `AuthorizeAction` as it is what it really means.
* [klarna-checkout] The previous `success` status now means `authorized`. 

## 0.11.0 to 0.11.7

* [payment] The injection of apis and payment to an action was moved to execute method. So there maybe a slight BC break if you depend on invalid exceptions thrown when api or payment not set correctly.

## 0.10 to 0.11

* [request] Postfix `Request` was removed. For example `CaptureRequest` become `Capture`.
* [request] `SimpleStatusRequest` was renamed to `GetHumanStatus`.
* [request] `BinaryMaskStatusRequest` was renamed to `GetBinaryStatus`.
* [request] All interactive request were replaced by reply concept. Moved to Reply namespace and renamed. For example `Request\Http\RedirectUrlInteractiveRequest` become `Reply\HttpRedirect`.
* [extension] The method `onInteractiveRequest` was renamed to `onReply`. The first parameter has to be an instance of `ReplyInterface`.
* [security] Method `createAuthorizeToken` method was added to `GenericTokenInterface`.
* [security] New argument `authorizePath` was added to `AbstractGenericTokenFactory` and `GenericTokenFactory`.
* [security][symfony] New argument `authorizePath` was added to `TokenFactory` from Symfony's bridge.

## 0.9 to 0.10

* [request] Class `GetHttpQueryRequest` was removed use `GetRequestRequest` instead.
* [request] Class `PostRedirectUrlInteractiveRequest` was moved to sub namespace `Http`.
* [request] Class `RedirectUrlInteractiveRequest` was moved to sub namespace `Http`.
* [request] Class `ResponseInteractiveRequest` was moved to sub namespace `Http`.
* [doctrine][orm] The column name `array` was renamed to `details` in mapping xml for `ArrayObject` class. You have to take care of the migration in your app code.
* [doctrine][mongodb] The field name `array` was renamed to `details` in mapping xml for `ArrayObject` class. You have to take care of the migration in your app code.
* [paypal ec] `Api` constructor arguments order was changed. Second argument `options` is now first, and the client now is second and optional.
* [paypal ec] `Api` methods which used FormRequest as argument now accept an array.
* [paypal ec] `Api` methods which returned Response now return an array.
* [paypal ec] Class `Payum\Paypal\ExpressCheckout\Nvp\Bridge\Buzz\Response` was removed.
* [paypal ec] Class `Payum\Paypal\ExpressCheckout\Nvp\Exception\HttpResponseAckNotSuccessException` was removed.

## 0.8 to 0.9

* [model] Method `CreditCardInterface::getCardHolder` renamed to `getHolder`
* [model] Method `CreditCardInterface::setCardHolder` renamed to `setHolder`
* [model] `CreditCardInterface` getters does not return `SensitiveValue` anymore. It is used only internally.
* [model] Methods `getExpiryMonth`, `setExpiryMonth`, `getExpiryYear`, `setExpiryYear` removed. Use `setExpiredAt` and `getExpiredAt` instead.
* [be2bill] `PaymentFactory` does not provide support of onsite payments. Use `OnsitePaymentFactory` instead.
* [omnipay] Switch to Omnipay v2.x.
* [omnipay] Rename `CaptureAction` to `OnsiteCaptureAction`. It would not support credit card payments. Use new `CaptureAction` for such payments.
* [request] `UserInputRequiredInteractiveRequest` request was removed.
* [registry] `StorageRegistryInterface::getDefaultStorageName` method was removed.
* [registry] `StorageRegistryInterface::getStorageForClass` renamed to `getStorage`. Do not take second argument any more.
* [registry] `StorageRegistryInterface::getStorages` does not take any arguments any more.

## 0.8.5 to 0.8.6

* [Security] Second argument of `GenericTokenFactory::createNotifyToken` is optional now.

## 0.7 to 0.8

* [Registry] `Registry::registerStorageExtensions` method was removed. the logic of the method is done internally.

## 0.6 to 0.7

* [Composer] All repositories were merged to `payum\payum` one. If you need only core change it to `payum\core`
* All classes they were previously in `Payum` namespace moved to `Payum\Core` one.
* `PaymentRegistryInterface::getPayments` method is added.
* `PaymentInterface::addApi` method signature was changed. Now it takes second argument `forcePrepend`.
* [Be2Bill][Doctrine] `Payum\Be2Bill\Bridge\Doctrine\Entity\PaymentDetails` is removed.
* [Be2Bill][Model] `Payum\Be2Bill\Model\PaymentDetails` is removed.
* [Payex][Doctrine] `Payum\Payex\Bridge\Doctrine\Entity\PaymentDetails` is removed.
* [Payex][Doctrine] `Payum\Payex\Bridge\Doctrine\Entity\AgreementDetails` is removed.
* [Payex][Model] `Payum\Payex\Model\PaymentDetails` is removed.
* [Payex][Model] `Payum\Payex\Model\AgreementDetails` is removed.
* [AuthorizeNet][Model] `Payum\AuthorizeNet\Aim\Model\PaymentDetails` is removed.
* [Paypal ExpressCheckout][Model] `BaseModel` was removed.
* [Paypal ExpressCheckout][Model] `Payum\Paypal\ExpressCheckout\Nvp\Model\PaymentDetails` was removed.
* [Paypal ExpressCheckout][Model] `Payum\Paypal\ExpressCheckout\Nvp\Model\RecurringPaymentDetails` was removed.
* [Paypal ExpressCheckout][Doctrine] `Payum\Paypal\ExpressCheckout\Nvp\Bridge\Doctrine\Entity\PaymentDetails` was removed.
* [Paypal ExpressCheckout][Doctrine] `Payum\Paypal\ExpressCheckout\Nvp\Bridge\Doctrine\Entity\RecurringPaymentDetails` was removed.
* [Paypal ExpressCheckout][Doctrine] `Payum\Paypal\ExpressCheckout\Nvp\Bridge\Doctrine\Document\PaymentDetails` was removed.
* [Paypal ExpressCheckout][Doctrine] `Payum\Paypal\ExpressCheckout\Nvp\Bridge\Doctrine\Document\RecurringPaymentDetails` was removed.

## 0.6.2 to 0.6.3

* [Storage] `AbstractStorage::findModelByIdentificator` does more strict model class comparison now. Only same classes are allowed. Subclasses not allowed any more.

## 0.5 to 0.6

* [Doctrine] `TokenizedDetails` mapping schema was updated. details field is now accept `NULL`.
* [Doctrine] `TokenizedDetails` entity was deprecated use `Token` instead.
* [Doctrine] `TokenizedDetails` mapping changed. The field `token` was renamed to `hash`.
* [Model] `TokenizedDetails::token` property was removed use `hash` one instead.
* [Security] `Random` class was moved to `Payum\Security` namespace.
* [Security] `TokenizedDetails` model was deprecated use `Token` instead.
* [Security] The default token generated in `TokenizedDetails::__constructor` not include `time()` any more.
* [Storage] The method `Storage::supportModel` accepts only model object. Support of model class was removed.
* [Storage] The method `Storage::findModelByIdentificator` was added to storage interface.
* [Request] `CaptureTokenizedDetailsRequest` was deprecated use `SecuredCaptureRequest` instead.
* [Request] `NotifyTokenizedDetailsRequest` was deprecated use `SecuredNotifyRequest` instead.

## 0.4 to 0.5

* A method `getIdentificator` was added to `StorageInterface` interface.
* `StorageExtension` not using scalar as model id any more. Use `Identificator` object instead.
* [Paypal ExpressCheckout][Doctrine] `PaymentDetails` mapping schema was updated. Two fields added: `returnurl`, `cancelurl`.

## 0.3 to 0.4

* Method `StatusInterface::markInProgress` renamed to `StatusInterface::markPending`
* Method `StatusInterface::isInProgress` renamed to `StatusInterface::isPending`
* `StatusInterface` introduce two new statuses: `expired` and `suspended`.
* `BinaryMaskStatusRequest::STATUS_IN_PROGRESS` renamed to `BinaryMaskStatusRequest::STATUS_PENDING`
* `PaymentInstructionAggregateInterface` class renamed to `DetailsAggregateInterface`
* `DetailsAggregateInterface` class moved to `Payum\Model` namespace
* `DetailsAggregateInterface::getPaymentInstruction` renamed to `DetailsAggregateInterface::getDetails`
* `PaymentInstructionAwareInterface` class renamed to `DetailsAwareInterface`
* `DetailsAwareInterface` class moved to `Payum\Model` namespace
* `DetailsAwareInterface::setPaymentInstruction` renamed to `DetailsAwareInterface::setDetails`
* `ActionApiAwareInterface` interface was deleted. Use combination of `ActionInterface` and `ApiAwareInterface` instead.
* `ActionPaymentAwareInterface` interface was deleted. Use combination og `ActionInterface` and `PaymentAwareInterface` instead.
* Action `ActionPaymentAware` was renamed to `PaymentAwareAction`.
* Exception `HttpResponseStatusNotSuccessfulException` was removed. Use `HttpException` instead.
* `HttpException` constructor signature changed. Now it is like any other basic exception.
* [Authorize.Net AIM] `PaymentInstruction` was renamed to `PaymentDetails` and moved to `Model` namespace.
* [Be2Bill] `PaymentInstruction` model was renamed to `PaymentDetails` and moved to `Model` namespace.
* [Be2Bill][Doctrine]`PaymentInstruction` entity was renamed to `PaymentDetails`.
* [Paypal ExpressCheckout] `PaymentInstruction` was renamed to `PaymentDetails` and moved to `Model` namespace.
* [Paypal ExpressCheckout][Doctrine] `PaymentDetails` mapping schema was updated. Two fields added: `l_billingtypennn`, `l_billingagreementdescriptionnnn`
* [Paypal ProCheckout] `PaymentInstruction` model was renamed to `PaymentDetails` and moved to `Model` namespace.

## 0.2 to 0.3

* The `Payment::execute` method signature changed. Now you have to explicitly set when to catch interactive requests or not.
* `InteractiveRequest` renamed to `BaseInteractiveRequest`.
* A method `supportModel` was added to `StorageInterface`.
* `NullStorage` was removed.
* [Authorize.Net AIM] Remove `fillRequest` method from `PaymentInstruction`.
* [Authorize.Net AIM] Remove `updateFromResponse` method from `PaymentInstruction`.
* [Authorize.Net AIM] `Payment` class was removed use `Payum\Payment` instead.
* [Be2Bill] Remove `toParams` and `fromParams` from `PaymentInstruction` class.
* [Be2Bill] `Payment` class was removed use `Payum\Payment` instead.
* [Paypal ExpressCheckout] Remove `toNvp` and `fromNvp` from `PaymentInstruction` class.
* [Paypal ExpressCheckout] `Payment` class was removed use `Payum\Payment` instead.

## 0.1 to 0.2

* `ModelInterface` interface was removed.
* `PaymentInstructionInterface` interface was removed.
* `CreatePaymentInstructionRequest` class was removed.
* `InstructionAwareInterface` moved to `Payum` namespace.
* `InstructionAwareInterface` renamed to `PaymentInstructionAwareInterface`
* `InstructionAwareInterface::setInstruction` renamed to `PaymentInstructionAwareInterface::setPaymentInstruction`
* `InstructionAggregateInterface` moved to `Payum` namespace.
* `InstructionAggregateInterface` renamed to `PaymentInstructionAggregateInterface`
* `InstructionAggregateInterface::getInstruction` renamed to `PaymentInstructionAggregateInterface::getPaymentInstruction`
* `SimpleSell` class was removed.
* Remove Model prefix from `Storages`.
* Change `Storages` namespace. It was `Payum\Domain\Storage\XXX` now `Payum\Storage\XXX`.
* [Authorize.Net AIM] `CaptureAction` now supports only `CaptureRequest` with the `PaymentInstruction` in it.
* [Authorize.Net AIM] `StatusAction` now supports only `StatusAction` with the `PaymentInstruction` in it.
* [Be2Bill] `CaptureAction` now supports only `CaptureRequest` with the `PaymentInstruction` in it.
* [Be2Bill] `StatusAction` now supports only `StatusAction` with the `PaymentInstruction` in it.
* [Paypal ExpressCheckout] `SyncRequest` was moved to core lib.
