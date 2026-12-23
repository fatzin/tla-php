<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A method without parameters that says what the object is in the terms of a TLA+
 * specification: an array with a value for each of its variables. Every execution
 * of the object must then be one that the specification allows, where a call that
 * changes none of these values is always allowed.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Refines
{
    /**
     * @param string $module the path of the `.tla` file, from the directory of this one; a `.cfg` beside it gives its constants
     * @param string|null $specification the name of the formula; that of the `.cfg`, or `Spec`, by default
     */
    public function __construct(public string $module, public ?string $specification = null)
    {
    }
}
