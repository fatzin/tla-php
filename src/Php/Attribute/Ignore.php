<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A public method that is left out of the model. The report lists it as not checked.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final readonly class Ignore
{
    public function __construct(public string $reason = '')
    {
    }
}
