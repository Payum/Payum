<?php

namespace Payum\Core\Storage;

use AllowDynamicProperties;
use Payum\Core\Exception\LogicException;
use Payum\Core\Model\Identity;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use WeakMap;

/**
 * @template T of object
 * @extends AbstractStorage<T>
 */
class FilesystemStorage extends AbstractStorage
{
    protected string $storageDir;

    protected string $idProperty;

    protected array $identityMap;

    /**
     * Ids of models whose class neither declares the id property nor allows dynamic properties, such as
     * Payout or Subscription under the default "payum_id". Setting one on them is deprecated since PHP 8.2.
     *
     * @var WeakMap<object, string>
     */
    private WeakMap $ids;

    public function __construct(string $storageDir, string $modelClass, string $idProperty = 'payum_id')
    {
        parent::__construct($modelClass);

        $this->storageDir = $storageDir;
        $this->idProperty = $idProperty;
        $this->ids = new WeakMap();
    }

    public function findBy(array $criteria): array
    {
        throw new LogicException('Method is not supported by the storage.');
    }

    protected function doFind(mixed $id): ?object
    {
        if (isset($this->identityMap[$id])) {
            return $this->identityMap[$id];
        }

        if (file_exists($this->storageDir . '/payum-model-' . $id)) {
            $model = unserialize(file_get_contents($this->storageDir . '/payum-model-' . $id));

            if (! $this->keepsIdOnModel($model)) {
                $this->ids[$model] = $id;
            }

            return $this->identityMap[$id] = $model;
        }

        return null;
    }

    protected function doUpdateModel(object $model): object
    {
        $id = $this->idOf($model);
        if (! $id) {
            $id = uniqid('', true);

            if ($this->keepsIdOnModel($model)) {
                (new ReflectionProperty($model, $this->idProperty))->setValue($model, $id);
            } else {
                $this->ids[$model] = $id;
            }
        }

        $this->identityMap[$id] = $model;
        file_put_contents($this->storageDir . '/payum-model-' . $id, serialize($model));

        return $model;
    }

    protected function doDeleteModel(object $model): void
    {
        if ($id = $this->idOf($model)) {
            unlink($this->storageDir . '/payum-model-' . $id);
            unset($this->identityMap[$id], $this->ids[$model]);
        }
    }

    protected function doGetIdentity(object $model): Identity
    {
        if (! $id = $this->idOf($model)) {
            throw new LogicException('The model must be persisted before usage of this method');
        }

        return new Identity($id, $model);
    }

    private function idOf(object $model): mixed
    {
        if (! $this->keepsIdOnModel($model)) {
            return $this->ids[$model] ?? null;
        }

        if (! property_exists($model, $this->idProperty)) {
            // a class allowing dynamic properties gets the id as one, as it always did
            $model->{$this->idProperty} = null;
        }

        return (new ReflectionProperty($model, $this->idProperty))->getValue($model);
    }

    /**
     * Whether the id is a property of the model: one its class declares, or a dynamic one it allows.
     */
    private function keepsIdOnModel(object $model): bool
    {
        if (property_exists($model, $this->idProperty) || $model instanceof stdClass) {
            return true;
        }

        for ($class = new ReflectionClass($model); $class; $class = $class->getParentClass()) {
            if ($class->getAttributes(AllowDynamicProperties::class)) {
                return true;
            }
        }

        return false;
    }
}
