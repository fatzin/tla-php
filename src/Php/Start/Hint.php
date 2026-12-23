<?php

declare(strict_types=1);

namespace TlaPhp\Php\Start;

/** A method worth a scenario, and why. */
final readonly class Hint
{
    /** @param list<array{text: string, option: ?string, line: int}> $reasons */
    public function __construct(public string $class, public string $method, public string $file, public int $line, public int $weight, public array $reasons)
    {
    }
}
