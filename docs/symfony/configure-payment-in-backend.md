# Configure payment in backend

Gateways in `config/packages/payum.yaml` change with a deploy. To let an admin add a gateway or change its
credentials from your backend, store the gateway configs in the database. Payum loads a stored config the
first time your code asks for that gateway and builds the gateway from it, the same way as one in your
configuration. [Store gateway configs in a database](../configure-gateway-in-backend.md) explains how Payum
reads them.

## Create the entity

```php
<?php
// src/Entity/GatewayConfig.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\GatewayConfig as BaseGatewayConfig;

#[ORM\Entity]
#[ORM\Table(name: 'gateway_config')]
class GatewayConfig extends BaseGatewayConfig
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    protected $id;
}
```

The `gateway_name`, `config` and `factory_name` columns come from Payum's mapping, which the bundle
registers. `config` holds the options as JSON. `factory_name` stays empty.

## Configure the bundle

Name the storage, and list the gateways an admin may choose from under `types`:

```yaml
# config/packages/payum.yaml
payum:
    dynamic_gateways:
        config_storage:
            App\Entity\GatewayConfig: { doctrine: orm }
        types:
            acme: Acme\Payum\AcmeGateway
            offline: Payum\Offline\OfflineGateway
```

Each key is the `type` a stored config names, and each value the gateway class. A stored config can only
name a type listed here, so a row in the table cannot make your application create any class it names.
Keep a type's key once configs use it: renaming it breaks the rows that store the old one.

## Store a config

A config's options are its `type` and the constructor arguments of the gateway's config class, by name.
Save it through the bundle's storage service:

```php
<?php
// src/Controller/Admin/GatewayConfigController.php

namespace App\Controller\Admin;

use App\Entity\GatewayConfig;
use Payum\Core\Storage\StorageInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class GatewayConfigController extends AbstractController
{
    public function __construct(
        #[Autowire(service: 'payum.dynamic_gateways.config_storage')]
        private readonly StorageInterface $gatewayConfigs,
    ) {
    }

    #[Route('/admin/gateways/acme-eu', methods: ['POST'])]
    public function create(): Response
    {
        /** @var GatewayConfig $gatewayConfig */
        $gatewayConfig = $this->gatewayConfigs->create();
        $gatewayConfig->setGatewayName('acme_eu');
        $gatewayConfig->setConfig([
            'type' => 'acme',
            'apiKey' => 'sk_test_123',
            'sandbox' => true,
        ]);

        $this->gatewayConfigs->update($gatewayConfig);

        return new Response('Saved.');
    }
}
```

The gateway name is the name you pass to `getGateway()` and `prepare()`. To edit a config, find it by name,
merge the new values into `getConfig()` and save it: `setConfig()` replaces all the options.

```php
[$gatewayConfig] = $this->gatewayConfigs->findBy(['gatewayName' => 'acme_eu']);
$gatewayConfig->setConfig(array_replace($gatewayConfig->getConfig(), ['sandbox' => false]));
$this->gatewayConfigs->update($gatewayConfig);
```

Always go through `payum.dynamic_gateways.config_storage`, not a Doctrine repository: when you
[encrypt the configs](encrypt-gateway-configs-stored-in-database.md), only this storage decrypts them.

## Build the admin form

The fields of the form are the constructor parameters of the gateway's config class. Read the class from
the gateway, `(new AcmeGateway())->configClass()`, and build a form type with one field per parameter:

```php
<?php
// src/Form/AcmeGatewayConfigType.php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;

final class AcmeGatewayConfigType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('type', HiddenType::class, ['data' => 'acme'])
            ->add('apiKey', PasswordType::class, ['always_empty' => false])
            ->add('sandbox', CheckboxType::class, ['required' => false])
        ;
    }
}
```

Bind it to the `config` property of a form for `GatewayConfig`, next to a `gatewayName` field. Payum
validates the options when it builds the gateway, through the config class's constructor.

## Use the gateway

A stored gateway works like one in your configuration:

```php
$captureToken = $payum->prepare('acme_eu', $payment, 'app_payment_done');
```

A name with no stored config throws `Payum\Core\Exception\InvalidArgumentException`. A stored config Payum
cannot build, because its `type` is not listed under `types` or its options do not construct the config
class, throws `Payum\Core\Exception\GatewayUnavailableException`. Catch it where a page picks a gateway, so
one broken config only affects that gateway. When a stored config and `payum.gateways` use the same
name, the stored config wins.

## Stored configs of 1.x gateways

A row with `factory_name` set and no `type` builds its gateway from that 1.x factory, as in Payum 1. It keeps
working. Move it to a `type` once its gateway package ships a gateway class.

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
