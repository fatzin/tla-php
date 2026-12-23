<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A boolean method without parameters that must return true at some point of every
 * execution. With `after`, the name of another such method: whenever that one
 * returns true, this one returns true then or later.
 *
 * It needs at least one #[Fair] method: otherwise the execution in which nobody
 * calls anything is a counterexample.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Eventually
{
    public function __construct(public ?string $after = null)
    {
    }
}
