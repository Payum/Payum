# Storages

Payum loads and saves your models through storages: the payment, the tokens that protect the payment URLs,
and, when you use them, customers, stored payment methods, subscriptions and the references webhooks are
matched by. Register one storage per model class under `payum.storages`, and the token storage under
`payum.security.token_storage`. [Storages](../storages.md) explains each model.

## Doctrine ORM

With DoctrineBundle installed and an ORM configured, the bundle registers Payum's XML mappings for you. They
map every field of Payum's models, so your entities only add a table and an id. The bundle also registers
the DBAL types those mappings use: `object`, which DBAL 4 removed, and `payum_identity`.

### Payments and tokens

```php
<?php
// src/Entity/Payment.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\Payment as BasePayment;

#[ORM\Entity]
#[ORM\Table(name: 'payment')]
class Payment extends BasePayment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    protected ?int $id = null;

    public function getId(): ?int
    {
        return $this->id;
    }
}
```

```php
<?php
// src/Entity/PaymentToken.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\Token;

#[ORM\Entity]
#[ORM\Table(name: 'payment_token')]
class PaymentToken extends Token
{
}
```

```yaml
# config/packages/payum.yaml
payum:
    security:
        token_storage:
            App\Entity\PaymentToken: { doctrine: orm }

    storages:
        App\Entity\Payment: { doctrine: orm }
```

The payment's `status` column is part of the mapping. Payum keeps it current after every command, so you
can query payments by status. Create the tables with a Doctrine migration.

To use your own order class instead of extending `Payment`, implement `Payum\Core\Model\PaymentInterface`
on it. See [Use your own payment model](../your-order-integration.md).

### Store customers and payment methods

An application that [saves payment methods](stored-payment-methods.md) stores the customer and the method.
Payum maps their columns. The links between them, and from your payment to them, point at your own classes,
so you map those:

```php
<?php
// src/Entity/Customer.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\Customer as BaseCustomer;

#[ORM\Entity]
#[ORM\Table(name: 'customer')]
class Customer extends BaseCustomer
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    protected ?int $id = null;
}
```

```php
<?php
// src/Entity/StoredPaymentMethod.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\CustomerInterface;
use Payum\Core\Model\StoredPaymentMethod as BaseStoredPaymentMethod;

#[ORM\Entity]
#[ORM\Table(name: 'stored_payment_method')]
class StoredPaymentMethod extends BaseStoredPaymentMethod
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'customer_id', nullable: true)]
    protected ?CustomerInterface $customer = null;
}
```

Then add the links to your payment entity. Redeclare each property with the attributes, keeping its type and
default:

```php
// in App\Entity\Payment
use Payum\Core\Model\CustomerInterface;
use Payum\Core\Model\StoredPaymentMethodInterface;

#[ORM\ManyToOne(targetEntity: Customer::class)]
#[ORM\JoinColumn(name: 'customer_id', nullable: true)]
protected ?CustomerInterface $customer = null;

#[ORM\ManyToOne(targetEntity: StoredPaymentMethod::class)]
#[ORM\JoinColumn(name: 'stored_payment_method_id', nullable: true)]
protected ?StoredPaymentMethodInterface $storedPaymentMethod = null;
```

Point `targetEntity` at your `User` class when the user is the customer, and implement
`Payum\Core\Model\CustomerInterface` on it.

### Store subscriptions

An application that runs [subscriptions](subscriptions.md) stores one more model, linked to the customer
and the stored method, and links each payment to its subscription:

```php
<?php
// src/Entity/Subscription.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\CustomerInterface;
use Payum\Core\Model\StoredPaymentMethodInterface;
use Payum\Core\Model\Subscription as BaseSubscription;

#[ORM\Entity]
#[ORM\Table(name: 'subscription')]
class Subscription extends BaseSubscription
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'customer_id', nullable: true)]
    protected ?CustomerInterface $customer = null;

    #[ORM\ManyToOne(targetEntity: StoredPaymentMethod::class)]
    #[ORM\JoinColumn(name: 'stored_payment_method_id', nullable: true)]
    protected ?StoredPaymentMethodInterface $storedPaymentMethod = null;
}
```

```php
// in App\Entity\Payment
use Payum\Core\Model\SubscriptionInterface;

#[ORM\ManyToOne(targetEntity: Subscription::class)]
#[ORM\JoinColumn(name: 'subscription_id', nullable: true)]
protected ?SubscriptionInterface $subscription = null;
```

### Store webhook references

Payum finds the payment a webhook is about from references it recorded when the payment was created. Keep
them in the database, or a webhook that arrives after the request that created the payment finds nothing:

```php
<?php
// src/Entity/ReferenceRecord.php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Payum\Core\Model\ReferenceRecord as BaseReferenceRecord;

#[ORM\Entity]
#[ORM\Table(name: 'payum_reference_record')]
class ReferenceRecord extends BaseReferenceRecord
{
}
```

```yaml
# config/packages/payum.yaml
payum:
    storages:
        App\Entity\ReferenceRecord: { doctrine: orm }
```

A storage of a `ReferenceRecord` class is all the bundle needs: it uses it as Payum's reference index. Only
one such storage is allowed. Never delete the rows: a provider can send a message about a payment months
later.

### Store token details as JSON

By default a token's details are stored as serialized PHP. To store them as JSON, so reading a token never
unserializes database data, add a migration extending
`Payum\Core\Bridge\Doctrine\Migrations\AbstractTokenDetailsToJsonMigration` and register the listener, in
the same deploy:

```yaml
# config/services.yaml
services:
    Payum\Core\Bridge\Doctrine\EventListener\StoreTokenDetailsAsJson:
        tags:
            - { name: doctrine.event_listener, event: loadClassMetadata }
```

[Store token details as JSON](../storages.md#store-token-details-as-json) shows the migration.

## Doctrine MongoDB ODM

Map Payum's documents in your document manager, and register the `object` type the token mapping uses
when the kernel boots:

```yaml
# config/packages/doctrine_mongodb.yaml
doctrine_mongodb:
    document_managers:
        default:
            mappings:
                payum:
                    is_bundle: false
                    type: xml
                    dir: '%kernel.project_dir%/vendor/payum/core/Bridge/Doctrine/Resources/mapping'
                    prefix: Payum\Core\Model
```

```php
<?php
// src/Kernel.php

namespace App;

use Doctrine\ODM\MongoDB\Types\Type;
use Payum\Core\Bridge\Doctrine\Types\ObjectType;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        if (! Type::hasType('object')) {
            Type::addType('object', ObjectType::class);
        }

        parent::boot();
    }
}
```

The directory is `vendor/payum/payum/src/Payum/Core/Bridge/Doctrine/Resources/mapping` when you install
`payum/payum` rather than `payum/core`. Extend the models as documents, with `#[ODM\Document]` and an
`#[ODM\Id]`, and use `{ doctrine: mongodb }` for their storages.

## A storage of your own

Implement `Payum\Core\Storage\StorageInterface`, register it as a service, and name the service:

```yaml
# config/packages/payum.yaml
payum:
    storages:
        App\Model\Payment:
            custom: App\Payment\ApiPaymentStorage
```

## Files, for tests

The filesystem storage keeps each model in a file. Use it in tests only:

```yaml
# config/packages/test/payum.yaml
payum:
    security:
        token_storage:
            Payum\Core\Model\Token:
                filesystem:
                    storage_dir: '%kernel.cache_dir%/payum'
                    id_property: hash

    storages:
        Payum\Core\Model\Payment:
            filesystem:
                storage_dir: '%kernel.cache_dir%/payum'
                id_property: number
```

## Supporting Payum

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

* [Become a sponsor](https://github.com/sponsors/payum)
