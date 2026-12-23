<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Stmt;

/** Stands after a statement that declare(ticks=N) counts. */
final class Tick extends Stmt
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public readonly int $every, array $attributes)
    {
        parent::__construct($attributes);
    }

    public function getSubNodeNames(): array
    {
        return [];
    }

    public function getType(): string
    {
        return 'Stmt_Tick';
    }
}
