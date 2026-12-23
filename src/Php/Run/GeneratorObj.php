<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The generator that a program holds. What it is doing is apart, so that nothing keeps this when the program drops it. */
final class GeneratorObj extends Obj
{
    /** @param \Closure(GeneratorRun): void $close what ends its body when the program drops it */
    public function __construct(public readonly GeneratorRun $run, private readonly \Closure $close)
    {
        parent::__construct('Generator');
    }

    public function __destruct()
    {
        ($this->close)($this->run);
        // The run and its fiber hold each other, and must not hold these.
        $this->run->key = null;
        $this->run->setValue(null);
    }
}
