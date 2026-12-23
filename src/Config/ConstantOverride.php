<?php

declare(strict_types=1);

namespace TlaPhp\Config;

/**
 * One entry of a CONSTANT section: `N = 3` sets a value, `Op <- Def` replaces an
 * operator by a definition. With `[Mod]` (`N = [Mod] 3`, `Op <- [Mod] Def`) the
 * entry applies in module `Mod` only.
 */
final readonly class ConstantOverride
{
    public function __construct(
        public string $name,
        public ?ConfigValue $value,
        public ?string $replacement,
        public ?string $module,
    ) {
    }
}
