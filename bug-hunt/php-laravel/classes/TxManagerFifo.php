<?php

declare(strict_types=1);

namespace Checks;

use TlaPhp\Php\Attribute\Invariant;

/** The same, with the order that the real suite's testCallbacksRunInFifoOrder asserts for one transaction. */
final class TxManagerFifo extends TxManagerCheck
{
    #[Invariant]
    public function callbacksRunInTheOrderTheyWereRegistered(): bool
    {
        return $this->ran === $this->mustRun;
    }
}
