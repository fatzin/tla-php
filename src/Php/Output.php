<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** What a command of the application's console did in a scenario. */
final class Output
{
    /** @param int $code what it exited with */
    public function __construct(public readonly int $code, public readonly string $text = '')
    {
    }

    public function isOk(): bool
    {
        return $this->code === 0;
    }
}
