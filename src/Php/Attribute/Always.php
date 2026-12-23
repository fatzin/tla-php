<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A boolean method that must return true for every step: every call that changes
 * the object. Its only parameter is the object as it was before the call, so it can
 * say what an invariant cannot, such as that a number never goes down. On a function
 * outside of a class, it is an array with the global variables as they were.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Always
{
}
