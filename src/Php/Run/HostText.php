<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** An object of the program that a function of the host may turn into a text. */
final class HostText implements \Stringable
{
    public function __construct(private readonly Interpreter $interpreter, private readonly Obj $object)
    {
    }

    public function __toString(): string
    {
        return $this->interpreter->toString($this->object);
    }
}
