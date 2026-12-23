<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node\Expr;

final readonly class ParameterInfo
{
    /** @param list<Expr>|null $values the arguments of #[Values] */
    public function __construct(
        public string $name,
        public Type $type,
        public ?Expr $default,
        public int $line,
        /** @var array{Expr, Expr}|null the arguments of #[Range] */
        public ?array $range = null,
        public ?array $values = null,
        /** The property a constructor parameter declares. */
        public bool $isPromoted = false,
    ) {
    }
}
