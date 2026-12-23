<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * The integers a parameter takes while checking, both ends included. A nullable
 * parameter also takes null.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Range
{
    public function __construct(public int $min, public int $max)
    {
    }
}
