<?php

declare(strict_types=1);

namespace Payum\Core\Tests\Action;

use ArrayObject;
use Nyholm\Psr7\ServerRequest;
use Payum\Core\Action\ObtainCreditCardAction;
use Payum\Core\CoreGatewayFactory;
use Payum\Core\Reply\HttpResponse;
use Payum\Core\Request\ObtainCreditCard;
use Payum\Core\Security\TokenInterface;
use Payum\Core\Template\CardForm;
use Payum\Core\Template\RendererInterface;
use Payum\Core\Tests\Mocks\Clock\FrozenClock;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

final class ObtainCreditCardActionTest extends TestCase
{
    public function testShouldShowTheFormUntilACardIsPosted(): void
    {
        $token = $this->createMock(TokenInterface::class);
        $token->method('getTargetUrl')->willReturn('https://shop.example.com/capture.php?payum_token=1');

        $renderer = $this->createMock(RendererInterface::class);
        $renderer
            ->expects($this->once())
            ->method('render')
            ->with(CardForm::TEMPLATE, [
                'actionUrl' => 'https://shop.example.com/capture.php?payum_token=1',
            ])
            ->willReturn('the form');

        try {
            $this->action([], $renderer)->execute(new ObtainCreditCard($token, new ArrayObject()));
            $this->fail('There is no card yet.');
        } catch (HttpResponse $reply) {
            $this->assertSame('the form', $reply->getContent());
            $this->assertSame('no-store', $reply->getHeaders()['Cache-Control']);
        }
    }

    public function testShouldGiveTheCardThatWasPosted(): void
    {
        $request = new ObtainCreditCard();
        $this->action([
            CardForm::FIELD => [
                'holder' => 'Jane Doe',
                'number' => '4242424242424242',
                'expiry' => '12/30',
                'cvc' => '987',
            ],
        ], $this->createMock(RendererInterface::class))->execute($request);

        $this->assertSame('4242424242424242', $request->obtain()?->getNumber());
    }

    public function testShouldAnswerA1xGatewayTheApplicationAddsItTo(): void
    {
        $gateway = (new CoreGatewayFactory())->create([
            'payum.action.obtain_credit_card' => static fn (ContainerInterface $container) => $container->get(ObtainCreditCardAction::class),
        ]);

        $reply = $gateway->execute(new ObtainCreditCard(), true);

        $this->assertInstanceOf(HttpResponse::class, $reply);
        $this->assertStringContainsString('name="payum_card[number]"', $reply->getContent());
    }

    public function testShouldLeaveOtherRequestsAlone(): void
    {
        $this->assertFalse($this->action([], $this->createMock(RendererInterface::class))->supports(new stdClass()));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function action(array $body, RendererInterface $renderer): ObtainCreditCardAction
    {
        return new ObtainCreditCardAction(
            new CardForm(new FrozenClock('2026-06-30')),
            (new ServerRequest('POST', 'https://shop.example.com/capture.php'))->withParsedBody($body),
            $renderer,
        );
    }
}
