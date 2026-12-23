<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node\Expr;

final readonly class PropertyInfo
{
    public function __construct(
        public string $name,
        public Type $type,
        public ?Expr $default,
        public bool $isReadonly,
        /** Whether code outside the class can assign it. */
        public bool $isWritable,
        public int $line,
    ) {
    }
}
