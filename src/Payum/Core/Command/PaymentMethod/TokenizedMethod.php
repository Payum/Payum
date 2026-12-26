<?php

declare(strict_types=1);

namespace Payum\Core\Command\PaymentMethod;

use Payum\Core\Command\PaymentMethod;
use Payum\Core\Exception\InvalidArgumentException;
use Payum\Core\Exception\LogicException;
use Payum\Core\Security\SensitiveValue;
use SensitiveParameter;

/**
 * A payment method the PSP already holds, named by the reference it gave out, such as the `pm_…` Stripe.js
 * creates in the browser.
 */
final class TokenizedMethod implements PaymentMethod
{
    private readonly SensitiveValue $reference;

    public function __construct(
        #[SensitiveParameter]
        string $reference,
    ) {
        if ('' === $reference) {
            throw new InvalidArgumentException('The payment method reference cannot be empty.');
        }

        $this->reference = new SensitiveValue($reference);
    }

    /**
     * @throws LogicException when the reference was lost by serializing the command
     */
    public function reference(): string
    {
        return $this->reference->peek() ?? throw new LogicException('The payment method reference is gone: it is never serialized. Execute the command in the request that received the reference instead of queueing it.');
    }
}
