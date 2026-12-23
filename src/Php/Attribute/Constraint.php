<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A boolean method without parameters that bounds the search: a state where it
 * returns false is checked, but no call is made from it. For classes whose
 * states never end, such as a log that grows.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Constraint
{
}
