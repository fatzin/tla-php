<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Value\Value;

/** Stops state generation once the state being looked for is found. */
final class FoundState extends \Exception
{
    /** @param array<string, Value> $state */
    public function __construct(public readonly array $state)
    {
        parent::__construct();
    }
}
