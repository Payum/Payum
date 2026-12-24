<?php

declare(strict_types=1);

namespace Payum\Core\Action;

use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Reply\HttpResponse;
use Payum\Core\Request\ObtainCreditCard;
use Payum\Core\Result\NextAction\RenderTemplate;
use Payum\Core\Template\CardForm;
use Payum\Core\Template\RendererInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Answers the 1.x ObtainCreditCard with core's own card form. Core does not register it: an application adds it
 * to the gateways it wants to collect cards for.
 */
final class ObtainCreditCardAction implements ActionInterface
{
    public function __construct(
        private readonly CardForm $form,
        private readonly ServerRequestInterface $httpRequest,
        private readonly RendererInterface $renderer,
    ) {
    }

    /**
     * @param ObtainCreditCard $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $card = $this->form->submit($this->httpRequest);

        if ($card instanceof RenderTemplate) {
            throw new HttpResponse($this->renderer->render($card->template, $card->context + [
                'actionUrl' => $request->getToken()?->getTargetUrl(),
            ]), 200, [
                'Cache-Control' => 'no-store',
            ]);
        }

        $request->set($card);
    }

    public function supports($request): bool
    {
        return $request instanceof ObtainCreditCard;
    }
}
