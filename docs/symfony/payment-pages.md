# Customize payment pages

Some gateways show the customer a page of their own during a payment, such as a card form or a "pay with
your wallet" button. Payum renders these pages with your application's Twig environment, so your Twig
functions, filters and globals work in them. This page shows how to put them in your own layout and how to
replace a template a gateway ships. [Customize payment pages](../payment-pages.md) explains how rendering
works.

## Use your own layout

Every gateway template extends a layout. By default it is `@PayumCore/layout.html.twig`, a bare HTML page.
Point the bundle at a layout of your own:

```yaml
# config/packages/payum.yaml
payum:
    templates:
        layout: 'payment/layout.html.twig'
```

The layout is a Twig template name, like any other in `templates/`. Define the four blocks a gateway fills
in it:

```twig
{# templates/payment/layout.html.twig #}
{% extends 'base.html.twig' %}

{% block stylesheets %}
    {{ parent() }}
    {% block payum_stylesheets '' %}
{% endblock %}

{% block body %}
    <main class="checkout">
        {% block payum_body '' %}
    </main>
{% endblock %}

{% block javascripts %}
    {{ parent() }}
    {% block payum_vendor_javascripts '' %}
    {% block payum_javascripts '' %}
{% endblock %}
```

| Block | What the gateway puts there |
| :--- | :--- |
| `payum_stylesheets` | Stylesheets, inside `<head>` |
| `payum_body` | The page content, such as the form |
| `payum_vendor_javascripts` | Scripts from the provider, such as its card widget |
| `payum_javascripts` | The gateway's own scripts |

The layout applies to every gateway.

## Render the page inside one of yours

When you execute a command yourself and the gateway needs to show a page, the result names a template.
Render it with `Payum\Core\Template\RendererInterface`, which you can autowire, and the fragment layout,
which prints the four blocks with no HTML document around them:

```yaml
# config/packages/payum.yaml
payum:
    templates:
        layout: '@PayumCore/fragment.html.twig'
```

```php
<?php
// src/Controller/CheckoutController.php

namespace App\Controller;

use App\Entity\Payment;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Payum;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Template\RendererInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CheckoutController extends AbstractController
{
    #[Route('/checkout/{id}/pay', name: 'app_checkout_pay')]
    public function pay(Payment $payment, Payum $payum, RendererInterface $renderer): Response
    {
        $result = $payum->getGateway('acme')->execute(CaptureCommand::forPayment($payment));

        if ($result->next instanceof RenderTemplate) {
            return $this->render('checkout/pay.html.twig', [
                'payment_form' => $renderer->render($result->next->template, $result->next->context),
            ]);
        }

        return $this->redirectToRoute('app_order_show', ['id' => $payment->getId()]);
    }
}
```

```twig
{# templates/checkout/pay.html.twig #}
{% extends 'base.html.twig' %}

{% block body %}
    <h1>Pay for your order</h1>
    {{ payment_form|raw }}
{% endblock %}
```

The bundle's capture route renders such pages for you. Do this only when the payment page is part of a
checkout page of your own.

## Override a gateway template

A gateway keeps its templates under a Twig namespace of its own, such as `@PayumAcme`. To change one,
register a directory of your own under the same namespace:

```yaml
# config/packages/twig.yaml
twig:
    paths:
        '%kernel.project_dir%/templates/payum/acme': PayumAcme
```

Copy the gateway's template to that directory under the same file name, such as
`templates/payum/acme/checkout.html.twig`, and change it. Twig looks in your directory first, so your file
wins, and any template you did not copy still comes from the gateway. The gateway's documentation names its
namespace. You can also read it from the gateway class: it is a key of the array that `templateNamespaces()`
returns.

Your template gets the same variables as the original: `layout`, `gateway`, `subject`, `token`, `command`
and `context`, plus any the gateway passes. Post forms back to `token.targetUrl`.
[Override a gateway template](../payment-pages.md#override-a-gateway-template) describes each one.

## The credit card form of 1.x gateways

A gateway that has not moved to Payum 2 asks the bundle for the customer's card details with a Symfony
form, rendered by `@PayumSymfonyBridge/obtainCreditCard.html.twig`. To render it with a template of your
own, name it under the `core` entry:

```yaml
# config/packages/payum.yaml
payum:
    gateways:
        core:
            payum.template.obtain_credit_card: 'payment/credit_card.html.twig'
```

The template gets the form as `form`. Copy the bundle's template as a starting point.

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
