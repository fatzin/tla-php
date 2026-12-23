<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/**
 * A model value from a .cfg file. A name like `p_1` (one letter, then `_`) has
 * type `p`: TLC refuses to compare it with anything but model values of the same
 * type or untyped ones. An untyped model value is unequal to every other value.
 */
final class ModelValue extends Value
{
    public readonly ?string $type;

    public function __construct(public readonly string $name)
    {
        $this->type = strlen($name) > 2 && $name[1] === '_' ? $name[0] : null;
    }

    protected function computeKey(): string
    {
        return 'm' . strlen($this->name) . ':' . $this->name;
    }

    public function getFamily(): Family
    {
        return Family::Model;
    }
}
