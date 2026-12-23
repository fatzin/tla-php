<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * The values a parameter takes while checking, and only those.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Values
{
    /** @var list<mixed> */
    public array $values;

    public function __construct(mixed ...$values)
    {
        $this->values = array_values($values);
    }
}
