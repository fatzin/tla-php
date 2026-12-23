<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A method without parameters whose result stands for the object: of two states
 * with the same result, only the first one found is looked at. For objects that
 * also keep a log or a counter that does not matter to what is checked.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class View
{
}
