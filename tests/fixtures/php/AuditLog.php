<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Fixtures\Php;

use TlaPhp\Php\Attribute\Constraint;
use TlaPhp\Php\Attribute\Invariant;

/** A log that grows without end, bounded for checking. */
final class AuditLog
{
    /** @var list<array<string, int>> */
    private array $entries = [];
    private int $last = 0;

    public function __construct(private readonly bool $strict)
    {
        if ($this->strict && !$strict) {
            throw new \LogicException();
        }
    }

    /** @param int<0, 2> $level */
    public function record(int $level): void
    {
        $entry = ['level' => $level, 'after' => $this->last];
        if ($this->strict && $level === 0) {
            $entry['level'] = 1;
        }
        $this->entries[] = $entry;
        $this->last = $level;
    }

    #[Constraint]
    private function isShort(): bool
    {
        return count($this->entries) < 3;
    }

    #[Invariant]
    private function chains(): bool
    {
        $previous = 0;
        foreach ($this->entries as $entry) {
            if ($entry['after'] !== $previous && !$this->strict) {
                return false;
            }
            $previous = $entry['level'];
        }
        return true;
    }
}
