<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Functional\Bridge\Doctrine\Storage;

use Payum\Core\Bridge\Doctrine\Storage\DoctrineStorage;
use Payum\Core\Model\Identity;
use Payum\Core\Tests\Functional\Bridge\Doctrine\OrmTest;
use Payum\Core\Tests\Mocks\Entity\TestModel;

final class DoctrineStorageOrmTest extends OrmTest
{
    public function testShouldUpdateModelAndSetId(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        $model = $storage->create();

        $storage->update($model);

        $this->assertNotNull($model->getId());
    }

    public function testShouldGetModelIdentifier(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        $model = $storage->create();

        $storage->update($model);

        $this->assertNotNull($model->getId());

        $identity = $storage->identify($model);

        $this->assertInstanceOf(Identity::class, $identity);
        $this->assertInstanceOf($identity->getClass(), $model);
        $this->assertEquals($model->getId(), $identity->getId());
    }

    public function testShouldFindModelById(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        $model = $storage->create();

        $storage->update($model);

        $requestId = $model->getId();

        $this->em->clear();

        $model = $storage->find($requestId);

        $this->assertInstanceOf(TestModel::class, $model);
        $this->assertEquals($requestId, $model->getId());
    }

    public function testShouldFindModelByIdentity(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        $model = $storage->create();

        $storage->update($model);

        $requestId = $model->getId();

        $this->em->clear();

        $identity = $storage->identify($model);

        $foundModel = $storage->find($identity);

        $this->assertInstanceOf(TestModel::class, $foundModel);
        $this->assertEquals($requestId, $foundModel->getId());
    }

    public function testShouldIdentifyProxyByItsMappedClass(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        $model = $storage->create();

        $storage->update($model);

        $requestId = $model->getId();

        $this->em->clear();

        $proxy = $this->em->getReference(TestModel::class, $requestId);

        $identity = $storage->identify($proxy);

        $this->assertSame(TestModel::class, $identity->getClass());
        $this->assertEquals($requestId, $identity->getId());

        $this->em->clear();

        $foundModel = $storage->find($identity);

        $this->assertInstanceOf(TestModel::class, $foundModel);
        $this->assertEquals($requestId, $foundModel->getId());
    }

    public function testShouldFindByCurrency(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        /** @var TestModel $model */
        $model = $storage->create();
        $model->setCurrency('USD');
        $storage->update($model);

        /** @var TestModel $model */
        $model = $storage->create();
        $model->setCurrency('USD');
        $storage->update($model);

        /** @var TestModel $model */
        $model = $storage->create();
        $model->setCurrency('EUR');
        $storage->update($model);

        $result = $storage->findBy([
            'currency' => 'USD',
        ]);

        $this->assertCount(2, $result);
        $this->assertContainsOnly(TestModel::class, $result);

        $result = $storage->findBy([
            'currency' => 'EUR',
        ]);

        $this->assertCount(1, $result);
        $this->assertContainsOnly(TestModel::class, $result);
    }

    public function testShouldFindByAllIfCriteriaIsEmpty(): void
    {
        $storage = new DoctrineStorage(
            $this->em,
            TestModel::class
        );

        /** @var TestModel $model */
        $model = $storage->create();
        $model->setCurrency('USD');
        $storage->update($model);

        /** @var TestModel $model */
        $model = $storage->create();
        $model->setCurrency('USD');
        $storage->update($model);

        /** @var TestModel $model */
        $model = $storage->create();
        $model->setCurrency('EUR');
        $storage->update($model);

        $result = $storage->findBy([]);

        $this->assertCount(3, $result);
        $this->assertContainsOnly(TestModel::class, $result);
    }
}
