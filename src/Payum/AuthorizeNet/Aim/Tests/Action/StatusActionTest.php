<?php

declare(strict_types=1);

namespace Payum\AuthorizeNet\Aim\Tests\Action;

use AuthorizeNetAIM_Response;
use Iterator;
use Payum\AuthorizeNet\Aim\Action\StatusAction;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Request\GetBinaryStatus;
use Payum\Core\Request\GetHumanStatus;
use Payum\Core\Request\GetStatusInterface;
use Payum\Core\Tests\GenericActionTest;
use PHPUnit\Framework\MockObject\MockObject;

final class StatusActionTest extends GenericActionTest
{
    protected $actionClass = StatusAction::class;

    protected $requestClass = GetHumanStatus::class;

    public function testShouldMarkNewIfDetailsEmpty(): void
    {
        $action = new StatusAction();

        $request = new GetBinaryStatus(new ArrayObject());

        $action->execute($request);

        $this->assertTrue($request->isNew());
    }

    public function testShouldMarkNewIfResponseCodeNotSetInModel(): void
    {
        $action = new StatusAction();

        $request = new GetBinaryStatus(new ArrayObject());

        $action->execute($request);

        $this->assertTrue($request->isNew());
    }

    public function testShouldMarkUnknownIfResponseCodeUnknown(): void
    {
        $action = new StatusAction();

        $model = new ArrayObject();
        $model['response_code'] = 'foobarbaz';

        $request = new GetBinaryStatus($model);

        $action->execute($request);

        $this->assertTrue($request->isUnknown());
    }

    public function testShouldMarkCapturedStatusIfArrayObjectHasResponseCodeApproved(): void
    {
        $action = new StatusAction();

        $model = new ArrayObject();
        $model['response_code'] = AuthorizeNetAIM_Response::APPROVED;

        $request = new GetBinaryStatus($model);

        $action->execute($request);

        $this->assertTrue($request->isCaptured());
    }

    public function testShouldMarkFailedStatusIfArrayObjectHasResponseCodeError(): void
    {
        $action = new StatusAction();

        $model = new ArrayObject();
        $model['response_code'] = AuthorizeNetAIM_Response::ERROR;

        $request = new GetBinaryStatus($model);

        $action->execute($request);

        $this->assertTrue($request->isFailed());
    }

    public function testShouldMarkPendingStatusIfArrayObjectHasResponseCodeHeld(): void
    {
        $action = new StatusAction();

        $model = new ArrayObject();
        $model['response_code'] = AuthorizeNetAIM_Response::HELD;

        $request = new GetBinaryStatus($model);

        $action->execute($request);

        $this->assertTrue($request->isPending());
    }

    public function testShouldMarkCanceledStatusIfArrayObjectHasResponseCodeDeclined(): void
    {
        $action = new StatusAction();

        $model = new ArrayObject();
        $model['response_code'] = AuthorizeNetAIM_Response::DECLINED;

        $request = new GetBinaryStatus($model);

        $action->execute($request);

        $this->assertTrue($request->isCanceled());
    }

    public static function provideResponseCodes(): Iterator
    {
        yield 'approved' => ['1', 'captured'];
        yield 'declined' => ['2', 'canceled'];
        yield 'error' => ['3', 'failed'];
        yield 'held for review' => ['4', 'pending'];
    }

    /**
     * @dataProvider provideResponseCodes
     */
    public function testShouldReadResponseCodeOfSdkResponse(string $responseCode, string $expected): void
    {
        $fields = array_fill(0, 68, '');
        $fields[0] = $responseCode;

        $response = new AuthorizeNetAIM_Response('|' . implode('|,|', $fields) . '|', ',', '|', []);

        (new StatusAction())->execute($request = new GetHumanStatus(get_object_vars($response)));

        $this->assertSame($expected, $request->getValue());
    }

    /**
     * @return MockObject|GetStatusInterface
     */
    protected function createGetStatusStub($model)
    {
        $status = $this->createMock(GetStatusInterface::class);

        $status
            ->method('getModel')
            ->willReturn($model)
        ;

        return $status;
    }
}
