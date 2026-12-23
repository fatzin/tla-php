<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** An engine of random numbers that the program wrote, for a Randomizer of the host. */
class HostEngine implements \Random\Engine
{
    public function __construct(private readonly Interpreter $interpreter, public readonly Obj $object)
    {
    }

    public function generate(): string
    {
        return $this->interpreter->callMethod($this->object, 'generate');
    }
}
