<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A boolean method that must return true after the constructor
 * and after every call. It may be private, and it is not an action.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Invariant
{
}
