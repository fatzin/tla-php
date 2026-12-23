<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Value\Value;

/** The value of a constant expression inside a definition: evaluated at its first use, and then known. */
final class Once
{
    public ?Value $value = null;

    /** @param \Closure(): Value $code */
    public function __construct(private readonly \Closure $code)
    {
    }

    public function get(): Value
    {
        return $this->value = ($this->code)();
    }
}
