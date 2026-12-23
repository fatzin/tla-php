<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node\Expr;

/** A class or enum as its source declares it. Nothing is executed or autoloaded. */
final class ClassInfo
{
    /** @var array<string, PropertyInfo> */
    public array $properties = [];
    /** @var array<string, MethodInfo> by lowercase name */
    public array $methods = [];
    /** @var array<string, Expr> */
    public array $constants = [];
    /** @var array<string, Expr|null> the cases of an enum, with their backing values */
    public array $cases = [];
    /** The full name of the class it extends. */
    public ?string $parent = null;
    /** @var list<PhpSourceError> what keeps this class from being translated; its constants may still be used */
    public array $errors = [];

    public function __construct(
        public readonly string $name,
        public readonly string $shortName,
        public readonly string $file,
        public readonly int $line,
        public readonly bool $isEnum,
    ) {
    }

    public function getMethod(string $name): ?MethodInfo
    {
        return $this->methods[strtolower($name)] ?? null;
    }
}
