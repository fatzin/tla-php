<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;

final readonly class PropertyDef
{
    /**
     * @param array<Node\AttributeGroup> $attributes
     * @param array<string, FunctionDef> $hooks
     */
    public function __construct(
        public string $name,
        public ?Node $type,
        public ?Node\Expr $default,
        public string $visibility,
        public string $writeVisibility,
        public bool $isReadonly,
        public bool $isStatic,
        public ClassDef $class,
        public array $attributes,
        public int $line,
        public array $hooks = [],
        public ?string $doc = null,
        /** Whether it has a value of its own, which its hooks may read and write. */
        public bool $isBacked = true,
        /** Its modifiers as written. */
        public int $flags = 0,
    ) {
    }
}
