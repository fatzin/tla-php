<?php

declare(strict_types=1);

namespace TlaPhp\Config;

/**
 * A value written in a .cfg file.
 *
 * `int` holds decimal digits as a string, `model` holds a model value's name,
 * `set` and `tuple` hold a list of ConfigValue.
 */
final readonly class ConfigValue
{
    /** @param string|bool|list<ConfigValue> $value */
    public function __construct(
        public ConfigValueKind $kind,
        public string|bool|array $value,
    ) {
    }
}
