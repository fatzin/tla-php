<?php

declare(strict_types=1);

namespace TlaPhp\Check;

/** Checks random behaviors instead of every state: TLC's -simulate and -generate. */
final readonly class Simulation
{
    public const int DEFAULT_DEPTH = 100;

    public function __construct(
        /** How many behaviors to try; null goes on until a violation or TLCSet("exit", TRUE). */
        public ?int $traces = null,
        /** How many steps each may take; -1 for no limit. */
        public int $depth = self::DEFAULT_DEPTH,
        /** Check only the states behaviors go through, and not every successor of each: -generate. */
        public bool $isGenerate = false,
    ) {
    }
}
