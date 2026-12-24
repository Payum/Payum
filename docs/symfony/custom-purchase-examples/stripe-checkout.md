# Stripe Checkout

Stripe Checkout sends your customer to a payment page that Stripe hosts, and back to your application. This
page shows how to configure it with PayumBundle. It assumes you have followed
[Get started](../get-it-started.md) and have the entities, routes and controllers from there.

## Install the package

Install the gateway with [Composer](https://getcomposer.org/):

```bash
composer require payum/stripe
```

## Configure the gateway

Register the gateway with your Stripe API keys:

```yaml
# config/packages/payum.yaml
payum:
    gateways:
        stripe:
            config: Payum\Stripe\StripeCheckoutConfig
            arguments:
                publishableKey: '%env(STRIPE_PUBLISHABLE_KEY)%'
                secretKey: '%env(STRIPE_SECRET_KEY)%'
                webhookSecret: '%env(STRIPE_WEBHOOK_SECRET)%'
```

The webhook secret cannot be empty. Leave the argument out until you have added a webhook endpoint in Stripe.

## Take a payment

Use `stripe` as the gateway name in the checkout controller from [Get started](../get-it-started.md). Nothing
else changes: the bundle's capture route sends the customer to Stripe and receives them when they come back.

## Receive webhooks

Stripe tells you by webhook about payments that clear later and customers who do not come back. In the Stripe
Dashboard, add an endpoint with the URL of the bundle's notify route for this gateway:

```text
https://example.com/payment/notify/unsafe/stripe
```

[Receive webhooks](../webhooks.md) covers this route, and
[Take payments with Stripe Checkout](../../stripe/checkout.md#receive-webhooks) lists the events to select.

## Supporting Payum

Payum is an MIT-licensed open source project. Its development is paid for by the community and our
customers. If you would like to join them, [become a sponsor](https://github.com/sponsors/payum).
