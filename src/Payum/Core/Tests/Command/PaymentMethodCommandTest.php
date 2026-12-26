<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Command;

use Payum\Core\Command\AuthorizeCommand;
use Payum\Core\Command\CaptureCommand;
use Payum\Core\Command\PaymentMethod\TokenizedMethod;
use Payum\Core\Exception\InvalidArgumentException;
use Payum\Core\Exception\LogicException;
use Payum\Core\Model\Payment;
use Payum\Core\Security\TokenInterface;
use PHPUnit\Framework\TestCase;
use function json_encode;
use function print_r;
use function serialize;
use function unserialize;

final class PaymentMethodCommandTest extends TestCase
{
    private const REFERENCE = 'pm_1NxQ2eLkdIwHu7ix';

    /**
     * @dataProvider provideCommands
     *
     * @param class-string<CaptureCommand|AuthorizeCommand> $class
     */
    public function testShouldCarryTheMethodToCharge(string $class): void
    {
        $method = new TokenizedMethod(self::REFERENCE);
        $token = $this->createMock(TokenInterface::class);

        $this->assertSame($method, $class::forPayment(new Payment(), paymentMethod: $method)->paymentMethod);
        $this->assertSame($method, $class::forToken($token, paymentMethod: $method)->paymentMethod);
        $this->assertNull($class::forToken($token)->paymentMethod);
        $this->assertSame(self::REFERENCE, $method->reference());
    }

    /**
     * @dataProvider provideCommands
     *
     * @param class-string<CaptureCommand|AuthorizeCommand> $class
     */
    public function testShouldNotWriteTheReferenceInClearText(string $class): void
    {
        $command = $class::forPayment(new Payment(), paymentMethod: new TokenizedMethod(self::REFERENCE));

        $this->assertStringNotContainsString(self::REFERENCE, serialize($command));
        $this->assertStringNotContainsString(self::REFERENCE, (string) json_encode($command));
        $this->assertStringNotContainsString(self::REFERENCE, print_r($command, true));
    }

    /**
     * @return iterable<string, array{class-string<CaptureCommand|AuthorizeCommand>}>
     */
    public static function provideCommands(): iterable
    {
        yield 'capture' => [CaptureCommand::class];
        yield 'authorize' => [AuthorizeCommand::class];
    }

    public function testShouldSayTheReferenceIsGoneAfterSerializing(): void
    {
        $method = unserialize(serialize(new TokenizedMethod(self::REFERENCE)));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('never serialized');

        $method->reference();
    }

    public function testShouldRefuseAnEmptyReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TokenizedMethod('');
    }
}
