<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * An action that is not postponed forever: when a call that changes the object
 * stays possible, one is made. With `strong`, also when it is only possible again
 * and again.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Fair
{
    public function __construct(public bool $strong = false)
    {
    }
}
