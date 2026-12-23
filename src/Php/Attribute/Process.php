<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/** A request, command or anything else that runs by itself. Its parameters are filled by type, as a container does. */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Process
{
    public function __construct(public int $times = 1)
    {
    }
}
