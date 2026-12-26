<?php

declare(strict_types=1);

namespace Payum\Core\Command;

/**
 * What the customer pays with, when the caller already has it.
 *
 * A minor release may add implementations, so a handler that dispatches on them needs a fallback.
 */
interface PaymentMethod
{
}
