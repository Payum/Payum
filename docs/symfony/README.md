# Symfony

PayumBundle integrates Payum with Symfony. You configure storages and gateways in
`config/packages/payum.yaml`, inject the `Payum` service where you take payments, and the bundle's routes
run the payment pages for you.

These pages describe Payum 2. If your application still runs Payum 1, follow the
[Payum 1 documentation](https://payum.dev/docs/v1/) until you
[upgrade](upgrading.md).

## Start

- [Get started](get-it-started.md) takes you through your first payment.
- [Upgrade to Payum 2](upgrading.md) is for applications that already use the bundle with Payum 1.

## Take payments

- [Register gateways](gateways.md): config classes, credentials from the environment, several accounts.
- [Payment operations](payment-operations.md): authorize, capture, refund, cancel and sync, from a route or
  from your code.
- [Purchase done action](purchase-done-action.md): read the outcome when the customer comes back.
- [Receive webhooks](webhooks.md): the notify URLs, and a queue for the provider's messages.
- [Save a payment method and charge it later](stored-payment-methods.md)
- [Charge a customer on a schedule](subscriptions.md)
- [Stop double captures](concurrency-and-idempotency.md): locking and idempotency keys.

## Set up

- [Storages](storages.md): Doctrine entities for payments, tokens, customers, methods and subscriptions.
- [Configure payment in backend](configure-payment-in-backend.md): gateways stored in the database.
- [Encrypt gateway configs stored in database](encrypt-gateway-configs-stored-in-database.md)
- [Customize payment pages](payment-pages.md): your layout, and overriding a gateway's templates.
- [Use your services in Payum](services.md): services, middleware and events.

## Reference

- [Configuration reference](configuration-reference.md)
- [Container tags](container-tags.md)
- [Console commands](console-commands.md)
- [Debugging](debugging.md)

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
