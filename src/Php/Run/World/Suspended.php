<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** A process reached an operation on the shared world whose answer is not known yet. */
final class Suspended extends \Exception
{
    /** @param list<mixed> $args */
    public function __construct(public readonly string $operation, public readonly array $args, public readonly string $phpFile, public readonly int $phpLine)
    {
        parent::__construct($operation);
    }
}
