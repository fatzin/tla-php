<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** Something the checker verifies, and the PHP that asks for it. */
final readonly class Check
{
    public function __construct(
        public string $label,
        public string $file,
        public int $line,
        public bool $isTemporal = false,
        /** Whether it is about a step, the state before a call and the one after it. */
        public bool $isStep = false,
    ) {
    }

    /** Whether a state alone can violate it. */
    public function isInvariant(): bool
    {
        return !$this->isTemporal && !$this->isStep;
    }
}
