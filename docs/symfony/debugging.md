# Debugging

## The profiler

With the Symfony profiler on, PayumBundle adds a Payum panel. For each request it lists every command Payum
ran: the gateway, the handler that answered it, the idempotency key, the token, the status before and after,
the webhook it came from, the result or failure, and the time it took. A repeated idempotency key answered
from the store is marked as replayed. The panel also lists every registered gateway, where it was
registered and the middleware its commands run through, plus your locking, idempotency, storage and dynamic
gateway settings. It never shows gateway options or keys.

The toolbar shows how many commands ran, how many failed, and the last status. Commands also appear on the
Performance panel, in the `payum` category.

## How a gateway is built

`debug:payum:gateway` lists each gateway's handlers, capabilities and middleware. See
[Console commands](console-commands.md#show-how-a-gateway-is-built).

## Logs

Payum logs through your application's logger. The bundle's logger extension, which records each request a
gateway runs, writes to the `payum` Monolog channel. Send that channel to a file of its own:

```yaml
# config/packages/monolog.yaml
monolog:
    channels: [payum]
    handlers:
        payum:
            type: stream
            path: '%kernel.logs_dir%/payum.log'
            channels: [payum]
```

## Listen to what happens

Payum dispatches events, such as `Payum\Core\Event\StatusChanged`, `CommandFailed` and `WebhookRejected`,
through Symfony's event dispatcher. A listener can log or alert on them. See
[Use your services in Payum](services.md#listen-to-payums-events) and [Events](../events.md).

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
