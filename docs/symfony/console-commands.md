# Console commands

PayumBundle adds these commands to `bin/console`. The examples use a gateway named `acme` and the
`App\Entity\Payment` entity.

## Show a payment's status

```bash
php bin/console payum:status acme --model-class='App\Entity\Payment' --model-id=1

Status: captured
```

The command asks the gateway for the status, so it works for gateways registered by their config class and
for 1.x gateways alike.

## Create a capture token

Send a customer a new payment link by email, or one who lost their way in the middle of a payment:

```bash
php bin/console payum:security:create-capture-token acme \
    --model-class='App\Entity\Payment' \
    --model-id=1 \
    --after-url=app_payment_done

Hash: oTA0w-SRaVY8U1pRr6MVshAtdjiogRENTlnJit6lYLg
Url: https://example.com/payment/capture/oTA0w-SRaVY8U1pRr6MVshAtdjiogRENTlnJit6lYLg
After Url: https://example.com/payment/done?payum_token=...
Details: App\Entity\Payment#1
```

`--after-url` takes a route name or a URL. Set `framework.router.default_uri` so the console builds URLs
with your domain rather than `localhost`.

## Create a notify token

For a provider that takes one notification URL for your whole account, create a token-protected URL to
paste into its dashboard. The model options are optional:

```bash
php bin/console payum:security:create-notify-token acme

Hash: oTA0w-SRaVY8U1pRr6MVshAtdjiogRENTlnJit6lYLg
Url: https://example.com/payment/notify/oTA0w-SRaVY8U1pRr6MVshAtdjiogRENTlnJit6lYLg
```

A gateway that verifies its webhooks itself does not need one: use `/payment/notify/unsafe/{gateway}`, as
[Receive webhooks](webhooks.md) shows.

## Show how a gateway is built

```bash
php bin/console debug:payum:gateway acme

Found 1 gateways

acme (Payum\Core\Gateway):
	Handlers:
	Payum\Core\Command\CaptureCommand => Acme\Payum\Handler\CaptureHandler
	Payum\Core\Command\RefundCommand => Acme\Payum\Handler\RefundHandler

	Capabilities:
	Capture
	Refund
	Webhooks

	Middleware:
	Payum\Core\Middleware\EndlessCycleDetectorMiddleware
	Payum\Core\Middleware\LockingMiddleware
	...
```

It lists the handler that answers each command, what the gateway can do, and the middleware every command
runs through, outermost first. For a 1.x gateway it lists the actions, extensions and APIs instead. Leave the
name out to list every gateway. `payum:gateway:debug` is an alias.

## Re-encrypt gateway configs

When you [encrypt gateway configs stored in database](encrypt-gateway-configs-stored-in-database.md), this
command saves every stored config again with the configured key. Use it to encrypt configs stored before you
set the key, and to move configs to a new key or library listed under `encryption.previous`. It exists only
when `dynamic_gateways.encryption` sets a key.

```bash
php bin/console payum:security:reencrypt-gateway-configs

Re-encrypted 3 gateway config(s).
```

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
