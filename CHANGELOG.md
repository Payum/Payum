# Changelog

## 2.0.0 (TBD)

* Add `Gateway::middleware()` and `Pipeline::middleware()`, the middleware a gateway runs, outermost first, and the `IdempotentResultReplayed` event, dispatched when `IdempotencyMiddleware` answers a repeated key from the store without running the handler. A profiler or debug command can show both without reading private properties or guessing a replay from a missing `HandlerResolved`
* Support Doctrine ORM 3 and DBAL 4, alongside ORM 2.14+ and DBAL 3, so an application can move to the current Doctrine majors without waiting on Payum, and one still on ORM 2 is not forced to upgrade with it. DBAL 2 is dropped. DBAL 4 removed the `object` type the shipped token mapping stores its details in; `Payum\Core\Bridge\Doctrine\Types\DbalObjectType` restores it with the same serialized format, so existing token rows read back unchanged and no migration is needed
* Add an opt-in way to store token details as JSON instead of serialized PHP: the `payum_identity` DBAL type, a `StoreTokenDetailsAsJson` metadata listener and `AbstractTokenDetailsToJsonMigration`, a Doctrine Migrations base class that converts the stored rows and the column on MySQL, MariaDB, PostgreSQL and SQLite, and rolls back. Reading a token then no longer unserializes database data, and the column can be read and queried. It is opt-in because it needs a migration, which an upgrade to 2.0 otherwise does not
* Support Symfony 6.4, 7 and 8, and drop Symfony 4.4 and 5.x, which no longer receive fixes. Every package's own `composer.json` carries the same constraints as the monorepo, so a split package installs with what was tested. `symfony/phpunit-bridge` moves to 8.1, which still runs on PHP 8.1
* Drop the abandoned `php-http/message-factory` and the unused `php-http/message` from `payum/core`, so installing Payum no longer prints an abandonment warning. Core and the shipped gateways already build requests with PSR-17. The deprecated `httplug.message_factory` and `httplug.stream_factory` keys still resolve: to PSR-17 factories, or to HTTPlug ones when an application installs `php-http/message-factory` for a 1.x gateway that type-hints it
* Fix the deprecated `httplug.client` config key failing to build, and with it every 1.x gateway factory, when `symfony/http-client` 7 or newer is the only HTTP client installed. Its `HttplugClient` implements PSR-18 only, which HTTPlug discovery does not accept, so the key now falls back to the PSR-18 client
* Add `Payum\Core\Security\HttpRequestVerifier`, which verifies a token from a PSR-7 `ServerRequestInterface` and checks it against that request's URI. Reading `$_SERVER` cannot be tested without polluting globals and has no meaning in a worker serving many requests (RoadRunner, Swoole, FrankenPHP) or a queue consumer replaying a webhook. The PlainPhp verifier, still the default, takes a PSR-7 request too and checks an HttpFoundation request against its own URI; passing it `$_REQUEST` is deprecated for removal in 3.0
* Add `Payum\Core\Security\TokenIssuerInterface` and `TokenPurpose`, one `create()` for every kind of token in place of a method per purpose. `Handler\Context::tokens()` returns it, so the handler API does not hand out a deprecated type, and `Payum::getTokenIssuer()` gives applications the same. `GenericTokenFactory` implements it, so the paths an application configured keep working, and a generic factory of its own is adapted
* Deprecate `GenericTokenFactoryInterface`, its aware interface and trait, `GenericTokenFactoryExtension` and `Payum::getTokenFactory()` for removal in 3.0. They were marked "removed in 2.0", which 2.0 cannot do while 1.x gateways depend on them
* Add `Payum\Core\Security\PaymentGrantInterface`, which `TokenInterface` now extends: what a token grants without the URLs a browser follows. Nothing stored changes
* Add `PaymentStatus::PartiallyCaptured`, `Disputed` and `ChargedBack`, and `CaptureResult::partiallyCaptured()`. A gateway can now say that only part of an authorization was taken, that a cardholder disputed a payment, or that the dispute was lost, instead of folding them into `Captured` or `Refunded` — a chargeback is not a refund the merchant chose. A 1.x `GetHumanStatus` reads the first as captured and the other two as unknown
* Add `Payum\Core\Legacy\ActionToHandlerAdapter` and one handler per command under `Payum\Core\Legacy\Handler` (`CaptureActionHandler`, `RefundActionHandler`, …). A gateway part-way through porting lists one in `handlers()` and the command is answered by the 1.x action it still declares, so it takes commands for an operation before that operation is rewritten
* Add `Payum\Core\Legacy\HandlerToActionAdapter`, which registers a handler as an action on a gateway a 1.x factory still builds. The handler runs through the same middleware as on a gateway built from handlers, so an author can write one operation the 2.0 way without first replacing the factory
* Add a BC conformance suite (`src/Payum/Core/Tests/Bc`, the `bc` PHPUnit testsuite and CI job). Every shipped gateway factory and three fixture gateways replay scripted operations on 2.x, once with 1.x requests and once with 2.x commands through `LegacyGatewayAdapter`, and are compared with what Payum 1.7.7 did. The expectations are recorded from a 1.x install, so the suite catches drift from 1.x rather than confirming 2.x against itself
* `Payum\Core\Model\Payment` and `Payout` implement `StatusAwareInterface`, so the shipped models record the status of every operation. Their Doctrine mappings gain a nullable `status` column (`status` on ODM), which needs a migration on ORM; a row stored before it reads as unknown. A subclass that declares and maps its own `$status` must drop it and can point Payum's `status` field at its existing column with an attribute override, and one with a `getStatus()` or `setStatus()` of its own must take the interface's signatures
* Fix `PayumBuilder::getPayum()` failing with "The host could not be detected" wherever there is no HTTP request, such as a console command, a cron job or a queue worker. The PlainPhp `TokenFactory` read the host from `$_SERVER` in its constructor, so a refund or a sync could not run from the command line without faking `HTTP_HOST`. It now reads it each time it builds a URL, so a worker never reuses the host of an earlier request, and throws a `LogicException` pointing at `setTokenFactory()` when no base URL was given and there is still no host
* Add `Payum\Core\Exception\NotImplementedException`, thrown by the handler stubs `payum/skeleton` generates, so an application can catch an operation a gateway lists but does not perform yet apart from other errors. It extends `Payum\Core\Exception\LogicException`
* Port `payum/offline` to 2.0: `OfflineGateway` and `OfflineConfig`, with handlers for capture, authorize, refund (also partial), cancel, sync and payout. Register it once per offline payment method (cash, bank transfer, store credit), each with its own config: `paid: false` keeps captured payments pending until they are paid, and `handlers:` replaces the gateway's handler for a command on that registration, such as one that takes the amount off a customer's store credit. Both classes can be extended, so a payment method of your own (`StoreCreditConfig`, `StoreCreditGateway`) carries its own settings, handlers, name and logo. `OfflineGatewayFactory` and its actions keep working, deprecated for removal in 3.0
* Build 2.x gateways from configs stored in a database. Pass the storage to `PayumBuilder::setGatewayConfigStorage()` and list the gateways a stored config may name with `addGatewayType('acme', AcmeGateway::class)`; a row's `type` option picks the gateway and its other options construct the gateway's config class. A stored gateway is built the first time it is asked for, the same way as one passed to `registerGateway()`, so an application with a gateway per merchant only builds the ones a request uses. A row whose type is not registered, or whose options the config class refuses, throws `Payum\Core\Exception\GatewayUnavailableException`. Rows with a `factory` keep building through their 1.x gateway factory. The ORM mapping's `factory_name` column is now nullable
* Add `Payum\Core\Bridge\Halite\Security\HaliteCypher`, which encrypts stored gateway configs with `paragonie/halite` (libsodium). `defuse/php-encryption` only receives maintenance fixes; `DefuseCypher` keeps working, and configs encrypted with it move to Halite by loading them through a decorator with the old cypher and saving them through one with the new
* Port Stripe.js to 2.0: `StripeJsGateway` and `StripeJsConfig`. The customer pays on your own page with Stripe's Payment Element, so 3-D Secure and every payment method you turn on in the Stripe Dashboard work. It captures, authorizes, captures part of an authorization, saves, charges and deletes payment methods, and creates, cancels and syncs subscriptions, with the webhooks for all of them. Every charge of a subscription is recorded as a payment you can refund and sync. `StripeJsGatewayFactory` keeps working, deprecated for removal in 3.0
* Require `stripe/stripe-php` 24. The 1.x Stripe actions keep sending no API version, so Stripe answers them with the version your account is on, as before. Code of your own that calls the SDK has to be checked against its changelog: it now sends the API version it was released with
* Fix a `TypeError` hiding the real error when a 1.x Stripe action could not reach Stripe. The SDK's `ApiConnectionException` is thrown instead
* Add a `paymentMethod` argument to `CaptureCommand` and `AuthorizeCommand`, for a payment method the caller already has. `Payum\Core\Command\PaymentMethod\TokenizedMethod` names one the PSP tokenised in the browser, such as Stripe's `pm_…`. It goes before the payment's stored method, is left out when the command is serialized, and is part of what an idempotency key identifies. `LegacyGatewayAdapter` refuses a command that carries one, because a 1.x request cannot pass it on
* `Payum::capture()`, `savePaymentMethod()` and `subscribe()` answer a `Challenge` next action, such as 3-D Secure: its parameters are posted to its URL, or the customer is redirected there when it has none. It used to throw, so a gateway that returned one needed a capture script of its own
* Port Stripe Direct to 2.0: `StripeDirectGateway` and `StripeDirectConfig` charge a payment method from the server through PaymentIntents, with 3-D Secure, authorization, full or partial capture, refunds, webhooks and charges of a stored payment method. Without a payment method it shows Payum's card form. `StripeDirectGatewayFactory` keeps working and is deprecated
* Fix the `stripe_direct` factory: `PayumBuilder` did not register it ([#691](https://github.com/Payum/Payum/issues/691)), and it could not turn the card a customer types in into a token, because `CreateTokenForCreditCardAction` was never added and named the card fields in a way Stripe does not accept
* Add `Payum\Core\Template\CardForm` and `@PayumCore/card_form.html.twig`, an accessible card form that checks the number, the expiry date and the security code and returns a `CreditCard`, or the form again with an error per field. `Payum\Core\Action\ObtainCreditCardAction` answers the 1.x `ObtainCreditCard` with it on the gateways an application adds it to, so the Symfony bridge is no longer needed for that
* Port Stripe Checkout to 2.0: `StripeCheckoutGateway` and `StripeCheckoutConfig`, which send the customer to a Checkout Session, the payment page Stripe hosts, in place of the card popup Stripe has retired. It takes cards that need 3-D Secure, payment methods that clear days later, authorizations captured later in full or in part, refunds, webhooks and stored payment methods. `StripeCheckoutGatewayFactory` keeps working as it did, deprecated for removal in 3.0

* Monetary values are expressed as `moneyphp/money` objects. Commands take a `Money`, results report one, `Payum\Core\Handler\Context::amount()` resolves "how much is this execution for" against the subject, and `Payum\Core\Model\Payment` and `Payout` answer `getMoney()`. Every integer accessor keeps working and keeps its meaning, so nothing has to change at once
* `Payum\Core\Model\MoneyAwareInterface` is how an application's own entity opts in, and `Payum\Core\Money\Amount` reads and writes an amount on a model whether or not it has. Both map over `totalAmount` and `currencyCode`, so **no storage or Doctrine mapping changes**: those two columns already hold everything a `Money` is made of
* Add a `Money\Currencies` service, with `Money\MoneyFormatter` and `Money\MoneyParser` defined against it. It knows ISO 4217 and moneyphp's crypto currencies out of the box, and an application registers its own through `PayumBuilder::addGlobalService()` — which is what makes a currency with 8 or 18 decimal places work rather than being rounded to 2 (#837, #1062)
* `Payum\Core\Action\GetCurrencyAction` answers for a currency ISO 4217 does not list by taking its exponent from that service, so an unported 1.x gateway handles one too. It takes an optional `Money\Currencies` in place of an `ISO4217`
* The PayPal Express Checkout, Pro Checkout and Masspay, Sofort and Authorize.Net AIM convert actions now send an exact decimal string rather than a float divided out by hand, which is what made a three-decimal currency lose a digit
* The 1.x information requests are answered from the services 2.0 injects, so a gateway still dispatching them keeps working with nothing registered by hand while it is ported. `GetHttpRequest` is filled from the PSR-7 `Psr\Http\Message\ServerRequestInterface` the container holds, `RenderTemplate` renders through `Payum\Core\Template\RendererInterface`, `GetToken` reads the token storage and `GetCurrency` reads ISO 4217. `ObtainCreditCard` stays with the framework integration. A ported action dispatches none of them: a handler is given the same information on `Payum\Core\Handler\Context` and names its template by returning a `Payum\Core\Result\NextAction\RenderTemplate` result
* `Payum\Core\Bridge\PlainPhp\Action\GetHttpRequestAction` and `Payum\Core\Bridge\Twig\Action\RenderTemplateAction` are deprecated and need removing from your config rather than replacing: core answers both requests on its own. Neither reads PHP's superglobals any more, so an application registering its own PSR-7 request, Twig environment or layout has it honoured by unported actions too
* Add `Payum\Core\Legacy\LegacyGatewayAdapter`, which drives a 1.x gateway — its factory and all its actions — with 2.0 commands, so an application that has moved to commands keeps access to the gateway packages that have not. Commands become the 1.x requests that mean the same thing, thrown replies become next actions, and the status is read back from the gateway's own status action. Redirect flows are unaffected: the token is passed through, so the same command still finishes the payment when the customer returns. A command carrying an amount, a reason or an idempotency key is refused rather than silently run without it, and `capabilities()` reports a best-effort list worked out from the actions the gateway registered
* Add `Payum\Core\Legacy\LegacyReply`, a next action carrying a 1.x reply 2.0 has no vocabulary for — the `HttpResponse` a 1.x action throws to render its own card form — and `Payum\Core\Gateway::supportsRequest()`, which answers whether any registered action claims a request without executing it
* Add `Payum\Core\Command\NotifyCommand` and `Payum\Core\Handler\NotifyHandlerInterface`, so a gateway built from handlers can receive what a PSP sends when a payment changes. Checking that a message is genuine and acting on it are separate methods: `verify()` returns a `Payum\Core\Handler\WebhookEvent` or throws, and `handle()` is given the event it produced, so a gateway cannot quietly skip the check
* A gateway whose PSP signs nothing says so with `WebhookEvent::unverified()` and re-reads the state with a `SyncCommand`, which makes the absence of a signature visible rather than looking like an omission
* `Payum\Core\Result\NotifyResult` carries a `Payum\Core\Result\Acknowledgement`, which is the answer the PSP gets. It defaults to 204 and exists for the PSPs that insist on a particular body. A message that fails verification is answered 400 with nothing in it
* Add `Payum\Core\Handler\Context::notifyUrl()`, `notifyToken()` and `gatewayName()`, so a gateway that takes a notification address per payment builds one in a line instead of reaching for the token factory
* `Payum\Core\Request\Notify` is translated to `NotifyCommand`, and a notify handler's acknowledgement is translated back to the `HttpResponse` reply a 1.x notify script catches
* Add `Payum\Core\Legacy\ReplyToNextAction`, the inverse of `ResultToReply`. A reply crossing between a 1.x action and a 2.0 caller comes back as the reply it was, a gateway's own reply class included, and a 1.x notify action's `HttpResponse` becomes the `Acknowledgement` on a `NotifyResult`. `ResultToReply::translate()` takes an optional renderer, so `RenderTemplate` is translated there too
* Add template rendering for gateways built from handlers. A handler returns `Payum\Core\Result\NextAction\RenderTemplate` naming a Twig template and `Payum::capture()` renders it, so a gateway ships a card form or a wallet button without writing rendering code. The result carries the template name and its context, never markup, which is what leaves the application's layout in charge
* Add `Payum\Core\Gateway\DeclaresTemplates`, so a gateway declares the Twig namespaces for the templates it ships. Templates under a namespace can include and import each other, and an application overrides one by registering its own directory under the same namespace
* Add `Payum\Core\Template\RendererInterface` and `Payum\Core\Bridge\Twig\TwigRenderer`. One renderer serves every gateway and is reached through `Payum::renderer()`; a gateway declaring its own is a build-time error, since replacing it would break every other gateway's templates
* Payum renders with the application's own Twig environment when one is registered as `twig.env` or `Twig\Environment`, through `PayumBuilder::addGlobalService()` or `setGlobalContainer()`, so gateway templates pick up its functions, filters, globals and extensions
* Add `PayumBuilder::setLayout()`, pointing every gateway template at a layout of your own. `@PayumCore/fragment.html.twig` renders the same blocks with no surrounding HTML document, for embedding Payum's output in a page of your own
* Every template is given the gateway, the subject, the token and the command by `Payum\Core\Middleware\TemplateRenderMiddleware`, so a handler naming a template does not have to pass them. Anything the handler passes under the same name wins
* Add `Payum\Core\Model\StatusAwareInterface`. A subject implementing it has its status kept current by Payum after every command, which makes it readable without a gateway and queryable in storage. Read it through `Payum\Core\Model\PaymentStatuses`
* `Result::$status` is null when an operation concluded nothing about the payment, so a declined refund does not read as a failed payment. `failed()` takes an optional status for a failure that really is terminal
* Add `Payum\Core\Gateway\DeclaresActions`, so a gateway can keep the 1.x actions it has not ported beside the handlers it has and move one operation at a time. Handlers answer first; anything without one falls through to the actions
* A 1.x request sent to a gateway built from handlers is translated to the command that means the same thing, so an application keeps working when a gateway package ports. `Capture`, `Authorize`, `Refund`, `Cancel`, `Payout` and `Sync` translate; `GetHumanStatus` and `GetBinaryStatus` are answered from the recorded status
* Add a middleware pipeline around command execution. `Payum\Core\Middleware\MiddlewareInterface` wraps a command, `PayumBuilder::addMiddleware()` registers one for every gateway, and a gateway declares its own through `Payum\Core\Gateway\DeclaresMiddleware`
* Extensions registered on a gateway now run for commands too, through `Payum\Core\Middleware\LegacyExtensionMiddleware`
* Add a command/handler model for gateways. A gateway describes itself and ships handlers that answer typed commands and return a result, instead of being assembled by a factory and interrupted by thrown replies. See the Gateways chapter in the docs
* Add `Payum\Core\Gateway\GatewayInterface`, which a gateway implements to declare its name, logo, website, config class and handlers. It replaces the gateway factory
* Add `Payum\Core\Config\GatewayConfig` for typed, self-validating gateway credentials, and `PayumBuilder::registerGateway()` to register one
* Add `Payum\Core\Command\{CaptureCommand, AuthorizeCommand, RefundCommand, CancelCommand, PayoutCommand, SyncCommand}` and a handler interface per command
* Add `Payum\Core\Model\SubjectInterface`, what a command operates on. `PaymentInterface` and `PayoutInterface` both extend it, so core works against a payout as readily as a payment
* Add `Payum\Core\Result\Result` with `PaymentStatus`, a `NextAction` describing what the customer must do, and a `Failure` carrying a portable reason plus the PSP's own code. Declines are results; infrastructure faults remain exceptions
* Add `Payum\Core\Handler\Context`, giving a handler the payment, the token, the inbound PSR-7 request and the PSP state
* Add `Payum\Core\Gateway\Capability`. Operation capabilities are derived from the handlers a gateway ships; `DeclaresCapabilities` covers the rest
* `Gateway::execute()` now accepts a command and returns a result. Passing anything else keeps the 1.x action behaviour, so existing gateways are unaffected
* Add `Payum\Core\DI\ContainerConfiguration`, whose `configureContainer()` lets a gateway contribute service definitions without knowing how a gateway is assembled, and `Payum\Core\DI\CreatesGateway`, which assembles it
* Declare `psr/http-message` and `psr/http-factory`, which core relies on directly

* Drop support for PHP 7.x and 8.0.x. The minimum supported version is PHP 8.1.x
* Drop support for Twig 1.x and 2.x. The minimum supported version is Twig 3.0
* Drop support for doctrine/persistence 1.x. The minimum supported version is 2.0
* Remove payum/iso4217 package
* Remove support for Propel storage
* Add support for doctrine/persistence 3.x
* Add support for ext-mongodb 2.x, which requires doctrine/mongodb-odm 2.11 or newer
* Fix `Payum\Core\Model\CreditCard` writing the raw card number, holder, security code and expiry date into `serialize()`, `var_export()` and a Doctrine mapping of its own fields. Its setters also filled the plain `$number`, `$holder`, `$securityCode` and `$expireAt` properties next to the `SensitiveValue`s, which nothing read. Those properties now stay `null` and are deprecated for removal in 3.0; a subclass reads the card through the getters
* Report an application's `payum.action.*` entry that a gateway registered with `registerGateway()` ignores. Such a gateway is built from handlers and never runs a 1.x action the application added through `addCoreGatewayFactoryConfig()`, `addGlobalService()` or its own container, so a `Convert` action that added fields to the provider's payload stopped doing so without a sign. `getPayum()` now raises a deprecation notice naming the gateway and each ignored entry

## 1.5.0 (2018-01-09)

* add tests for encoded requests
* add RequestTokenVerifier, use league uri to check urls
* require league/uri 5 in core too
* add support of omnipay v3
* Upgrade phpunit
* removed PHP 5.5/5.6 support
* Change community gateway for Braintree
* Some docs improvements
* Removed unused use referencing Sonata Admin Bundle
* [stripe] add create subscription action.
* [be2bill] add support of 3dSecure.
* [payex] remove doctrine from deps
* [payex] upd test wsdl link
* [offline] added refund and payout actions to offline gateway

## 1.4.3 (2017-09-01)
* [bridge][omnipay-v3] make compatible with OmnipayV3Bridge

## 1.4.2 (2017-06-21)

* [paypal-ec] Re-factor CancelRecurringPaymentsProfileAction as actions proxy
* [paypal-ec] Change CancelRecurringPaymentsProfileAction namespace
* [paypal-ec] Fix PayPal express checkout NVP Cancel action support scope

## 1.4.1 (2017-06-21)

* [core] Do not use base api classes where it is appropriate
* [core] Do not use GatewayAwareAction class. Use interface + trait
* [sofort] add an exception if invalid config key given
* [sofort] Add ability to disable notifications.
* [doc] Minor gramatical changes
* [doc] Add new Uniteller gateway for ^1.4 version
* [doc] Update instant-payment-notification.md
* [doc] Upgrade 3rd party libs requirments
* [doc] Update examples.md
* [doc] Add docs on how to encrypt and store gateway configs in database

## 1.4.0 (2017-03-24)

* [security] Add ability to crypt data stored to database
* [doc] Fix broken repo url

## 1.3.11 (2017-03-22)

* [klarna][checkout] Fix default uris options are not set correctly to config obj.
* [doc] Fix scripts links
* [doc] Fix config include, when create a capture url
* [doc] Correct description for catchReply argument.
* code style fixes

## 1.3.10 (2017-02-03)

* [bridge][symfony] Allow choices to be defined as callbacks.
* [docs] Fix code examples. Add namespace imports to code examples
* [docs] Put all docs in one place.
* [travis] Fix library version conflict
* [travis] Prevent build fails when commit often.

## 1.3.9 (2017-01-31)

* [paypal][rest] Fix testsFix comments starting with # are deprecated
* [core] Twig 2.x - compatibility
* [paypal][ec] Mark reversed payments failed
* [doc] various typo fixes and improvements 

## 1.3.8 (2016-10-04)

* [gateway] Remove `guzzle.client` from the gateway factory config
* [doc][paypal-rest] Init payment class variable with correct model class name.
* [skeleton] Update AuthorizeAction.php
* fix tests, failed after some changes in league/uri lib.
* [doc] Fix typo

## 1.3.7 (2016-09-16)

* [paypal] Add support of Paypal Pro Hosted payments.
* [stripe] error not detected in some cases.
* [stripe] add an action to get a credit card token from payment details.
* [paypal-ec] add support of cancel request.
* [security] Add createCancelToken method
* [skeleton] Remove deprecated features from skeleton.
* [be2bill] fix composer.json
* Require payum/core 1.3 as minimum version.
* Reuse splitsh-lite tool to split main repo.
* [doc] fix various typos.

## 1.3.6 (2016-07-25)

* [gateway] Better handing for exception thrown on onPostExecute while processing an exception (EntityManager is closed issue).

## 1.3.5 (2016-07-13)

* Made ApiAwareTrait interface tolerant

## 1.3.4 (2016-06-09)

* [paypal][masspay] Fix bugs.
* Updated guzzle6-adapter dependency & rolled back a workaround
* Added tests for Httplug client & message/stream factories
* Fix for Guzzle6 default client creation
* Exception messages fix (added php-http/curl-client to hints)
* Default config values priority fix
* Fixed default client creation for CurlAdapter; added httplug.stream_factory to default options
* fix doc typos

## 1.3.3 (2016-05-31)

* [twig] Postpone twig configuration and paths injection.
* [registry] fix exception message in getStorage method when object is given.
* add better messages on errors in api aware trait
* Fix stripe auto open
* [registry] Return dynamically stored gateways.
* [registry] First check factory option from config. Deprecate getFactoryName method
* [registry] Do not fallback to static registry in dynamic one. Use fallback for that.

## 1.3.2 (2016-04-29)

* [doc] Add how to contribute from sub repository doc
* [paypal][rest] Return the api context in the config closure
* [symfony] Do not fail on empty request stack
* [registry] Keep already created gateway instances

## 1.2.9 (2016-04-29)

* [symfony] Do not fail on empty request stack

## 1.3.1 (2016-04-15)

* [paypal] Add support of Paypal Masspay.
* [paypal][ec] Fix usage of PENDINGREASON (paymentinfo instead of paymentrequest).
* [paypal][rest] Fixes and cleanups
* [core] Introduce ApiAwareTrait, GatewayAwareTrait, GenericTokenFactoryAwareTrait.
* [core] Add AuthorizePaymentAction.
* [doc] Add docs for EventDispatcherExtension.

## 1.3.0 (2016-03-29)

* Foundation for payouts. Payout model, generic actions.
* Foundation for direct bank debit. BankAccount model.
* Decouple from Guzzle6. Use Httplug instead.
* Replace league/url (abandoned) with league/uri.

## 1.2.8 (2016-03-25)

* [stripe] Allow use of explicitly passed credit card.
* [bridge][symfony] Add Symfony's template engine aware `RenderTemplateAction` action.

## 1.2.7 (2016-03-24)

* [stripe] Subscription billing.

## 1.2.6 (2016-03-18)

* [bridge][symfony] add obtain credit card action builder.
* [builder] Revert "[builder] Allow create a gateway without explicit factory set. The core one is used."

## 1.2.5 (2016-03-16)

* [stripe] add ability to store credit card and charge it later.
* [bridge] Allow Symfony 3 request stack
* [doc] small doc fixes

## 1.2.4 (2016-03-07)

* [credit-card] Fixes **regression** in the bundle. Symfony's validator marks all fields as invalid on credit card form submission.
* [skeleton] fix some typos.

## 1.2.3 (2016-03-04)

* [spl] add get method to array object. with default option.

## 1.2.2 (2016-03-01)

* [security] add ensure var is sensitive value method.
* [security] add __debugInfo to SensitiveValue object.
* [doc] various doc fixes

## 1.2.1 (2016-02-22)

* [doc] Update list of supported gateways
* Add subtree split bin
* Update deps of symfony phpunit bridge.
* [sofort] Add sofort gateway
* Add Gitter badge
* [doc] Remove links to payum.org.
* [doc] Create a main documentation landing page. prepare for payum.org shut down.


## 1.2.0 (2016-02-12)

* Supports Symfony 3.x
* [symfony] Add GatewayFactoryBuilder
* [symfony] Add CoreGatewayFactoryBuilder
* [symfony] Add TokenFactoryBuilder
* [symfony] Add HttpRequestVerifierBuilder
* [symfony] Add ContainerAwareRegistry
* [symfony] Add ContainerAwareCoreGatewayFactory
* [twig] Improve twig loader injection. Inject it to custom twig instance. Do not inject the loader several times.
* [builder] Allow to add configs several times and merge them, including core gateway, gateway, factory configs.
* [builder] Allow create a gateway without explicitly setting a factory. The core one is used.
* [http] Remove encription curl options, use default ones.
* [paypal-ec] Fixed paypal status does not detect cancelled payments
* [stripe] Updates stripe api to 2.0 - 3.x version.

## 1.1.4 (2016-01-14)

* [offline] add canceled status
* [skeleton] Require payum/core with needed fix

## 1.1.3 (2015-12-26)

* [builder] Add abiliry to pass gateway factory factory, as callable
* [action][creditcard] pass token with the request so that actionUrl is set.

## 1.1.2 (2015-12-17)

* [paypal-ec] Do not overwrite previous query parameters when adding cancelled=1 to cancel url.

## 1.1.1 (2015-12-16)

* [paypal-ec] Fix status action. The status must be pending when user comes back from Paypal side. 

## 1.1.0 (2015-12-11)

* Supports PHP7
* [builder] Add ability to customize concrete gateway factory config.
* [action] Set action url to obtain credit card form
* [security] Implement JsonSerializable interface of SensitiveValue.
* [paypal-ec] Implemented DoCapture PayPal method
* [paypal-ec] Add support of authorize request
* [paypal-ec] Fixing an issue with marking paypal payment as canceled
* [bridge][symfony] Fix response status code in obtain credit card action.
* [offline] Add authorize action
* [klarna] Add support of payment model. add converter for it.
* [klarna] Add timeout tolerant fetch\create\update order.

## 1.0.0 (2015-11-09)

* [payumBuilder] add `addCoreGatewayFactoryConfig` method
* [payum] add `getTokenStorage` method to payum object
* [paypal][ec] better handling of cancelled payments.
* [paypal][ec] add support of order confirmation step.
* [stripe] pass payum token to obtain stripe token action.
* [security] set token hash to token model if not set
* [symfony] add gateways choice form type.
* [payumBuilder][omnipay] skip broken gateways.
* [payumBuilder][builder] auto register omnipay's factories.
* [be2bill] Improve capture and notify actions, do not rely on session. Fully working solution.
* [exception] add suggestion on how to troubleshoot request not supported issues.
* [gateway] Allow use of injected api and gateway in `supports` method.
* [doc] add Payum vs Omnipay doc.
* [authorize.net] Use official sdk authorizenet/authorizenet-php deprecation.

## 1.0.0-BETA4 (2015-09-29)

* [reply] remove "continue", clicking on it user can do double payment
* [factory] Add `UpdateRecurringPaymentProfileAction` config on PaymentFactory.

## 1.0.0-BETA3 (2015-09-28)

* [facade] add ability to pass builders (closures) to Payum facade builder, various bug fixes.

## 1.0.0-BETA2 (2015-09-25)

* [registry] add ability to disable auto adding of storage extensions.
* [registry] Add FallbackRegistry
* [facade] add Payum facade and its builder
* [doc] Update supported-gateways.md
* [paypal-ec] Fix empty paypal description
* Licence owner is changed

## 1.0.0-BETA1 (2015-08-14)

* Drop support of php5.3 and php5.4
* [vendors] Make some libraries non required. They are still required but "softly".
* [http-client] Reuse PSR-7 as http client.
* [twig] Move javascript vendors to separate twig block
* [factory] Introduce core gateway factory.
* [request] Add setter\getter for parameters property in RenderTemplate request. Remove context.
* [request] Add ability to pass first\current models with obtain credit card request.
* [symfony] Fix compatibility with Symfony 2.7
* [symfony] Add EventDispatcherExtension.
* [payex] Change exception message
* [paypal][rest] require stable version of sdk.
* [paypal][api] Replace $request by $fields
* [klarna] Klarna Invoice Update
* [klarna] Use sandbox recurring base uri if sandbox mode.
* [stripe] Add currency to checkout token template
* [stripe] Set stripe form payment action if variable exists
* [stripe] Use stripe javascript object only after the script is loaded
* [tests] use ::class whenever its possible
* [travis] Run tests on php7

## 0.15.4 (2015-09-29)

* [reply] remove "continue", clicking on it user can do double payment
* [factory] Add `UpdateRecurringPaymentProfileAction` config on PaymentFactory.

## 0.15.3 (2015-08-03)

* [buzz] Do not force TLSv1 Cipher for NSS.

## 0.15.2 (2015-06-10)

* [paypal-ec] Add `UpdateRecurringPaymentsProfile` require and an action for it.

## 0.15.1 (2015-04-28)

* [composer] Require stable versions

## 0.15.0 (2015-04-27)

* [extension] Rework extension. Introduce context.
* [storage] Change `StorageInterface::findBy` returned value. It must be an array of object. or empty.
* [doctrine][mongo] add a mapping for GatewayConfig.
* [doc] document iso4217 use cases.
* [request] decouple GetCurrency request from Payum\ISO4217 lib.
* [gateway] Allow pass custom instance of iso4217.
* [travis] sudo: false
* Add payum/iso4217 to composr deps.
* Rename Order to Payment
* Rename Payment and PaymentXXX classes to Gateway and GatewayXXX ones.
* [action] Add ability to get ISO4217 info. Add a request and action for that. Simply payment interface.
* [action] use Convert request in CapturePaymentAction.
* [request] Add convert request. Remove FillOrderDetails one.
* [symfony] Add `CreditCardDateValidator` validator.
* [request] Make `GetHumanStatus` request compatible with interface.
* [payment] add setter and getter for credit card on payment.
* [stripe] add support of direct payments.
* [stripe] improve payment status handling, add support of authorize\refund. better handling of pending.
* [klarna] Klarna return amount
* [klarna] Klarna credit invoice
* [klarna] Klarna resend invoice
* [klarna-checkout] allow use of v2.0 SDK.
* [klarna-checkout] check if acceptHeader property exists.
* [klarna-checkout] change constant names
* [klarna-checkout] add support of klarna checkout recurring payments.

## 0.14.7 (2015-09-29)

* [reply] remove "continue", clicking on it user can do double payment
* [factory] Add `UpdateRecurringPaymentProfileAction` config on PaymentFactory.

## 0.14.6 (2015-06-10)

* [paypal-ec] Add `UpdateRecurringPaymentsProfile` require and an action for it.

## 0.14.5 (2015-04-15)

* [bridge][symfony] allow unset checkbox field (sandbox for example) on payment config form.
* [composer] add symfony\validator package to dev dependencies.

## 0.14.4 (2015-04-08)

* [symfony] Add `CreditCardDate` constraint. Checks that expiration date is greater than today.

## 0.14.3 (2015-04-03)

* Introduce Payment model. Deprecate Order model.
* Introduce Gateway interfaces and classes. Deprecate Payment ones.
* [doc] add basic examples.

## 0.14.2 (2015-03-13)

* [klarna-invoice] Fix payment factory. Always runs in live mode. 

## 0.14.1 (2015-03-12)

* [paypal-ec] Add CancelRecurringPaymentsProfileAction. 
* [doc] update list of supported payments

## 0.14.0 (2015-02-20)

* [payment-factory] pass config to core payment factory too.
* [payment-factory] allow set default config to payment factory.
* [payment-factory] add factory name and title to the payment config.
* [payment-factory] return default options when call createConfig.
* [doc] add EloquentStorage to list of support storages.
* [doc] add Propel2Storage to list of supported storages.
* [doc] add Propel1Storage to supported storages.
* [security] add token factory extension.
* [security] use composition of token factories. move some code to plain php bridge.
* [offline] if order details are set don't set it again.
* [storage] Add storage method findBy code improve tests include base models and example schema.
* [registry] Add DynamicRegistry registry.
* [symfony][form] Add payment config form, and payment factories choice.
* [registry] Introduce payment factories registry interface.
* [payex] add missed action to factory.
* [paypal-express-checkout] Paypal request parameters should be lowercased.
* [paypal-pro] fix api in factory.
* [payment-factory] options lower case
* [payment-factory] allow set which actions\apis\extensions must be prepend.

## 0.13.0 (2014-12-26)

* [ssl] Added cURL Options for the PayPal Sandbox SSL 3.0 Vulnerability (POODLE)
* [payment] remove all addXXX methods from PaymentInterface.
* [payment] Introduce `PaymentFactoryInterface`. Simplify exist factories.
* [request] Add missed markSuspended method to GetStatusInterface.
* [request] Allow get raw content of the request.
* [reply] Add ability to set Http StatusCode and headers.
* [action] Remove generic order action. Improve execute same request with details action.
* [action] Execute same request with details has to be the last action.
* [storage] Rename methods. Improve usage of Identity.
* [doctrine] fix mapping of `details` field in the order model. It has to be object.
* [buzz] Create default curl client, if no client is passed
* [security] Reuse league/url while manipulation with tokens urls.
* [security] Making `afterPath` optional on `TokenFactoryInterface`.
* [paypal-pro] Add support of refunds.
* [paypal-pro] Refactor Paypal Pro, remove not used stuff, simplify logic.
* [omnipay] Allow install Omnipay bridge ONLY as a standalone package. Not shipped with payum/payum any more.
* [symfony] Allow configure min max expiration years.
* [docs] Add chapter about refund.

## 0.12.9 (2014-12-24)

* [authorize.net] Amount must be decimal.
* [request] add `getFirstModel` method to `Generic` request.

## 0.12.8 (2014-12-13)

* [action] Back port from master a `GenericOrderAction`. Fixes "Attempted to call method "getClientId" in done script but got array instead of order" 

## 0.12.7 (2014-12-11)

* [klarna-checkout] Mark failed if error_code set in details.

## 0.12.6 (2014-11-20)

* [action] Add `NotifyOrderAction` action.

## 0.12.5 (2014-11-11)

* [doc] add sagepay and redsys to list of supported payments.
* [security] token factory should accept Identificator instance as model.
* [paypal-ec] use capture\authorize details as details for notify token.

## 0.12.4 (2014-11-10)

* [request] add cancel request.
* [stripe] description in template must have default val.

## 0.12.3 (2014-11-08)

* [paypal-ec] Allow purchase order with custom details

## 0.12.2 (2014-11-07)

* [security] Added cURL Options for the PayPal Sandbox SSL 3.0 Vulnerability (POODLE)
* [omnipay-bridge] catch invalid credit card exception.

## 0.12.1 (2014-10-31)

* [symfony-bridge][forms] Fix exception "there is only 'years' option available."
* [symfony-bridge] Add obtain credit card basic template.
* [doc] add Silex to the list of supported frameworks.

## 0.12.0 (2014-10-29)

* [action] add basic get http request action.
* [action] `ExecuteSameRequestWithModelDetailsAction` now do sub request for empty details too.
* [request] move `ModelAwareInterface` to model namespace and `TokenAwareInterface` to Security one.
* [request] add `Refund` request
* [request] remove usages of STATUS_SUCCESS and all related methods.
* [request] `BaseModelAware` request was renamed to `Generic` one.
* [request] move logic from `SecuredXXX` requests to `Generic`, remove all `SecuredXXX` requests.
* [tests] reduce code duplications in tests, introduce `GenericActionTest`.
* [stripe] add `GetHttpRequestAction` to checkout factory.
* [stripe] add `GetHttpRequestAction` to js factory.
* [bridge][symfony] add `ObtainCreditCardAction` and credit card form to bridge from bundle.
* [bridge][symfony] add symfony response to reply converter.
* [orders] unified interface for all possible payments.
* [order][paypal] set automatically notify url if not defined.
* [order][doctrine] add mongo and orm mappings for order model.
* [order][payex] add fill order details action.
* [order][paypal-pro]  add fill order details action.
* [offline] add fill order details action.
* [omnipay-bridge] add fill order details action.
* [omnipay-bridge] refactor tests, add auto fill of returnUrl, cancelUrl and clientIp.
* [omnipay-bridge] fix undefined offset 1 error. set holder name as first name always.
* [klarna-checkout] fix bad request. merchant.id invalid.
* [klarna-checkout] Remove GlobalXXXConnector. Replace CaptureAction with Authorize one.
* [klarna-invoice] add refund support.
* [paypal] correctly recognize authorize status.
* [paypal] add make status action aware of refunded payment status.

## 0.11.8 (2014-10-19)

* [klarna-checkoout] set correctly orderid in notify action.
* [klarna-invoice] populate klarna from details must be inside try catch block.

## 0.11.7 (2014-09-29)

* [payment] Critcal bug fix. It was possible to mix credentials of different payments if you use them in single process.

## 0.11.6 (2014-09-28)

* [paypal][ipn] do not update express checkout related info when session has expired.
* [klarna] add `CreditPart` action.

## 0.11.5 (2014-09-18)

* [klarna] error_code has to be int.

## 0.11.4 (2014-09-17)

* [klarna] fix encoding when setting error code, message back to details.

## 0.11.3 (2014-09-17)

* [storage] fix bug "Interface Doctrine\Common\Persistence\Proxy does not exist".

## 0.11.2 (2014-09-16)

* [paypal-pro] `StatusAction` has to accept `GetStatusInterface`, not only `GetBinaryStatus` instance.

## 0.11.1 (2014-09-15)

* [omnipay] Fix undefined offset 1 error. No more splits, the holder name is set as a first name.
* [doctrine][registry] fix ability to get a storage by passing doctrine proxy object.

## 0.11.0 (2014-09-10)

* [klarna] add klarna invoice support.
* [request] add authorize request.
* [tests] upgrade phpunit up to 4.x
* [request] Rename interactive requests to replies. `RedirectUrlInteractiveRequest` become `HttpRedirect` reply.
* [request] Remove `Request` postfix. CaptureRequest become just Capture.
* [request] Rename `SimpleStatusRequest` to `GetHumanStatus` request.
* [request] Rename `BinaryMaskStatusRequest` to `GetBinaryStatus` request.

## 0.10.0 (2014-07-31)

* [doc] fix typos, improve examples, get-it-started page.
* [paypal ec][api] simplify Api class constructor. The client is optional now.
* [paypal ec][api] Api methods now takes array as argument and return array as well. Do not expose buzz outside Api.
* [tests] remove fragile functional tests.
* [composer] fix typos in composer.json
* [http] add client ip and user agent to the get http request.
* [doctrine] rename `array` property to `details`.
* [stripe] add stripe.js, checkout support. 
* [template] use twig as a templating engine.
* [template] add twig factory, simplify first setup.
* [template] allow configure a layout.
* [request] remove deprecated requests.
* [registry] decouple `StorageRegistry` from payments removing name argument.

## 0.9.3 (2014-07-21)

* [doctrine] Quote a column  `array` in metadata for `ArrayObject` class. Array is a reserved word in some databases.

## 0.9.2 (2014-07-08)

* [request] fix post redirect interactive request, it has to extend response interactive request.

## 0.9.1 (2014-07-08)

* [be2bill] fix capture with aliased credit card.

## 0.9.0 (2014-06-17)

* [registry] decouple `StorageRegistry` from payments. The `name` argument was removed.
* [security] allow create notify token without model set.
* [creditcard] allow set null as expire at date.
* [creditcard] allow secure credit card sensitive values.
* [creditcard] `CreditCardInterface` getters does not return `SensitiveValue` anymore.
* [creditcard] rename credit card method `setCardholder` and `getCardholder` to just `setHodler` and `getHolder`.
* [creditcard] use `DateTime` to represent expire date.
* [spl] the method `ArrayObject::validatedNotEmpty` was renamed to `validateNotEmpty`.
* [request] remove `UserInputRequeredRequest` request.
* [omnipay] support Omnipay version >=2.
* [omnipay] add `OnsiteCaptureAction`.
* [omnipay] allow obtain credit card in `CaptureAction`.
* [omnipay] fix not imported namespace, onsite capture, prepare for obtain cc.
* [omnipay] add support of POST redirect.
* [paypal-pro] allow obtain credit card.
* [be2bill] allow obtain credit card.
* [authorize.net] allow obtain credit card.
* [paypal] Add DoReferenceTransactionActionAction and DoReferenceTransactionActionRequest
* [security][symfony] Pass bollean true to url generator. Fixes fatal error on an old symfony's versions.

## 0.8.8 (2014-05-29)

* [request] add ObtainCreditCardRequest.
* [model] add credit card model.
* [security] add mask util. allows mask strings with diff options.
* [doc] configure TokenStorage to use hash field as idPropery.

## 0.8.7 (2014-05-05)

* [request] add simple status request.

## 0.8.6 (2014-05-01)

* [security] allow create notify token without model set.

## 0.8.5 (2014-04-16)

* [be2bill] should not use capture onsite action when aliased credit card used.

## 0.8.4 (2014-04-16)

* [be2bill] api endpoint has ".php" at the end. Fixes temporal glitches with api.

## 0.8.3 (2014-04-14)

* [security][symfony] Fix bug: `PHP Fatal error:  Undefined class constant 'ABSOLUTE_URL' in ...`

## 0.8.2 (2014-04-10)

* [paypal] Set return\cancel (if not set) url from secured capture request.
* [paypal] Add NotifyAction to PaymentFactory.
* [paypal][action] Add generic NotifyAction.
* [security] Fix `GenericTokenFactory`. It did not handle afterPath correctly, when it is url.
* [symfony][request] move symfony's response interactive request to bridge.

## 0.8.1 (2014-04-08)

* [security] symfony's TokenFactory now require UrlGeneratorInterface.
* import namespaces.
* [security][symfony] move HttpRequestVerifier from bundle to bridge.
* [security][symfony] move TokenFactory from symfony bundle to bridge.
* [security] TokenFactory accepts urls as targetPath and afterPath.
* [doc] added laravel to supported frameworks list.
* [offline] wrap model by ArrayObject from bridge.
* [offline] Fixing Notice: Undefined index: paid in ...

## 0.8.0 (2014-04-02)

* [paypal][pro] set bigger timeout to prevent test fails
* [klarna] add support of klarna checkout payment.
* [zend][storage] add zend table gateway storage.
* [omnipay] do not wrap omnipay's exceptions in capture action.
* [security] add generic token factory.
* [security] introduce token factory.
* [action] add tests for notify action
* [request] add response interactive request.
* [payex] remove duplicated tests.
* [registry] register storage extensions lazily.

## 0.7.2 (2014-01-18)

* [be2bill][api] add a method to verify params hash.

## 0.7.1 (2014-01-12)

* [registry] `SimpleRegistry::registerStorageExtensions` method is deprecated.

## 0.7.0 (2013-12-26)

* merge all payment gateway into one payum repository and setup subtree split.
* move all current root classes to core namespace.
* [request] add `GetHttpQueryRequest` request
* [request] add `PostRedirectUrlInteractiveRequest` request
* [request] remove deprecated `XXXDetailsAggregatedModelsAction` actions.
* [request] use execute same request with model details action
* [payment] making `findSupport` method more specific on the return value. Now it returns false when not supported action.
* [composer] add missed libs to replace section
* [security] improve token hash generator
* [security] prevent accidental storing of sensitive info
* [security] wrapp sensitive values to prevent its saving somewhere
* [security] use SensitiveValue to safely process card number etc.
* [storage][filesystem] add identity map for filesystem storage.
* [payment] add `forcePrepend` argument to `Payment::addApi` method.
* [registry] add `SimpleRegistry::registerStorageExtensions` helper method.
* [registry] add `PaymentRegistryInterface::getPayments` method.
* [doctrine][orm] add mapping for simple model.
* [doctrine][mongo] add mapping for simple model.
* [model] add simple unified array model.
* [authorize.net] remove payment details custom model. Use ArrayObject from core or your own.
* [be2bill] add support of  be2bill onsite payments
* [be2bill] fix. capture with credit card should support if `CARDCODE` provided.
* [paypal express checkout][model] remove custom model and doctrine mapping for it.
* [paypal] Allow set custom params to authorize token url
* [payex][model] remove custom model and doctrine mapping for it.

## 0.6.5 (2013-11-22)

* [request] CaptureDetailsAggregatedModelAction is deprecated.
* [request] SyncDetailsAggregatedModelAction is deprecated.
* [request] StatusDetailsAggregatedModelAction is deprecated.

## 0.6.4 (2013-11-19)

* [exception] improve message of request not supported exception.
* [registry] improve exception messages for getStorageForClass method.

## 0.6.3 (2013-10-27)

* [composer] lower required php version from 5.3.9 to 5.3.3

## 0.6.2 (2013-10-27)

* [doctrine] add functional tests for doctrine storage and mongo manager
* [storage] move identificator to model namespace. deprecate storage one

## 0.6.1 (2013-10-26)

* [doctrine] deprecate bridge models. provide mappings for basic ones

## 0.6.0 (2013-10-25)

* [mongo] add custom type `ObjectType` to avoid probmels with mongo.
* [request] add base status request.
* [security] allow set any details to token.
* [storage] better handling of id property in filesystem storage.
* [storage][mongo] add mongodb support
* [doc] add managing notifications doc
* [doc] add get it started doc
* [registry] add simple registry
* [storage] schedule for update models set in action
* [storage] do not throw on not supported identifier
* [security] introduce security layer. added `HttpRequestInterface`, `TokenInterface`
* [storage][extension] update model after last request is executed
* [storage][extension] update model on exception as well.
* [storage] add `StorageInterface::findModelByIdentifier` method. update abstract storage
* [storage] add abstract storage
* [storage] mark deprecated `Storage::supportModel`
* [log] add documentation.
* [log] adjust log messages.
* [log] suggest monolog as logger.
* [extension] add debug extension that wrtite call stack to log
* [extension] add PSR-3 log extensions
* [request] `StatusRequestInterface` now extends `ModelRequestInterface`
* [spl] add `ArrayObject::validatedKeysSet` to check array key present or not

## 0.5.4 (2013-07-15)

* [security] make details property optional in `TokenizedDetails` model
* [request] add instant payment notifications request

## 0.5.3 (2013-06-24)

* No changes 

## 0.5.2 (2013-06-24)

* [request] move `CaptureTokenizedDetails` request from the bundle

## 0.5.1 (2013-06-12)

* [spl] add `ArrayObject::validatedKeysSet` to check array key present or not.

## 0.5.0 (2013-06-03)

* add the architecture doc
* add `StorageRegistryInterface::getStorages` method
* add `RegistryInterface` interface.
* [storage] ensure models always is saved
* [storage] add `StorageInterface::deleteModel` method
* [security] add targetUrl, afterUrl to TokenizedDetails model
* [security] introduce `TokenizedDetails` model
* [storage] add identificator model to easy find payment models
* fix suggest section of `composer.json`
* add keywords to `composer.json`
* add `StorageRegistryInterface` interface
* add `PaymentRegistryInterface` interface

## 0.4.0 (2013-04-04)

* remove `HttpResponseStatusNotSuccessException`
* rename `ActionPaymentAware` to `PaymentAwareAction`
* remove `ApiAwareActionInterface`
* remove `PaymentAwareActionInterface`
* rename instruction aware\aggregate models to details ones
* add expired and suspended statuses.
* rename `StatusRequestInterface::isInProgress` to `isPending`
* remove `ArrayObject::offsetsExists` method.
* add `ArrayObject::validateNotEmpty` method

## 0.3.1 (2013-03-28)

* allow any stable buzz version

## 0.3.0 (2013-03-11)

* add `forcePrepend` option to `PaymentInterface::addAction` method
* add `ArrayObject::ensure` method. do not create nested models arrays
* fix variaty bugs in ArrayObject implementation
* add an action for `PaymentInstructionAggregate` models
* remove null storage
* add storage extension
* add extensions
* add omnipay to the list of supported payments
* change doctrine version to stable in composer
* ability to set several APIs to the `Payment` instance
* fix `ArrayObject::replace` method
* add `BaseModelRequest` and `BaseModelInteractiveRequest`
* update list of supported payments
* add `setModel` method to a request
* catch interactive requests to payment and reutrn it

## 0.2.0 (2013-02-08)

* move `SyncRequest` request from paypal express checkout
* add `NullStorage`
* rework storages, change name, namespace
* remove `SimpleSell` request
* rework `PaymentInstructionAggregate\Aware` interfaces
* remove `CreatePaymentInstructionRequest` class
* remove `ModelInterface` and `PaymentInstruction` interfaces
* add testo lib (generates code examples using test cases)
* add travis status to readme
* add travis

## 0.1 (2012-12-07)

* add status request
* add interactive request
* rename aggregate -> aware
* add domain model
* add storages support
* initial classes and interfaces.

