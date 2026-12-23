<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;

/** PHP's rules for passing values to declared types. */
final class Types
{
    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /**
     * Converts a value to a type as PHP does.
     *
     * @param Node $type an identifier, a name, or a nullable, union or intersection type
     * @return array{bool, mixed} whether the type allows it, and the converted value
     */
    public function convert(Node $type, mixed $value, bool $isStrict, ?ClassDef $self, ?ClassDef $static): array
    {
        if ($type instanceof Node\NullableType) {
            return $value === null ? [true, null] : $this->convert($type->type, $value, $isStrict, $self, $static);
        }
        if ($this->allows($type, $value, $self, $static)) {
            return [true, $value];
        }
        $names = [];
        foreach ($type instanceof Node\UnionType ? $type->types : [$type] as $part) {
            if ($part instanceof Node\Identifier) {
                $names[$part->toLowerString()] = true;
            }
        }
        if (is_int($value) && isset($names['float'])) {
            return [true, (float) $value];
        }
        if ($isStrict || $value === null || is_array($value)) {
            return [false, $value];
        }
        if ($value instanceof Obj) {
            return isset($names['string']) && $this->interpreter->classOf($value)->getMethod('__toString') !== null
                ? [true, $this->interpreter->toString($value)]
                : [false, $value];
        }
        foreach (['int', 'float', 'string', 'bool'] as $scalar) {
            if (!isset($names[$scalar])) {
                continue;
            }
            // A union prefers int only for what is written as one.
            if ($scalar === 'int' && isset($names['float']) && is_string($value) && is_numeric($value) && !is_int($value + 0)) {
                continue;
            }
            if ($scalar === 'int' && is_float($value) && isset($names['float']) && floor($value) !== $value) {
                continue;
            }
            try {
                return [true, Weak::convert($scalar, $value)];
            } catch (\TypeError) {
                continue;
            }
        }
        return [false, $value];
    }

    public function allows(Node $type, mixed $value, ?ClassDef $self, ?ClassDef $static): bool
    {
        if ($type instanceof Node\Identifier) {
            // The parser writes those of PHP in small letters.
            return match ($type->name) {
                'mixed' => true,
                'int' => is_int($value),
                'float' => is_float($value),
                'string' => is_string($value),
                'bool' => is_bool($value),
                'true' => $value === true,
                'false' => $value === false,
                'null', 'void' => $value === null,
                'array' => is_array($value),
                'iterable' => is_array($value) || ($value instanceof Obj && $this->interpreter->classOf($value)->isA('Traversable')),
                'object' => $value instanceof Obj,
                'callable' => $this->interpreter->toLambda($value) !== null,
                'static' => $value instanceof Obj && $static !== null && $this->interpreter->classOf($value)->isA($static->name),
                'self' => $value instanceof Obj && $self !== null && $this->interpreter->classOf($value)->isA($self->name),
                default => false,
            };
        }
        if ($type instanceof Node\Name) {
            if (!$value instanceof Obj) {
                return false;
            }
            $name = $type->isSpecialClassName() ? match ($type->toLowerString()) {
                'self' => $self->name ?? '',
                'static' => $static->name ?? '',
                default => $self?->parent?->name ?? '',
            } : $type->name;
            return $value->class === $name || $this->interpreter->isInstance($value, $name);
        }
        if ($type instanceof Node\NullableType) {
            return $value === null || $this->allows($type->type, $value, $self, $static);
        }
        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $part) {
                if ($this->allows($part, $value, $self, $static)) {
                    return true;
                }
            }
            return false;
        }
        if ($type instanceof Node\IntersectionType) {
            foreach ($type->types as $part) {
                if (!$this->allows($part, $value, $self, $static)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    public static function show(Node $type): string
    {
        return match (true) {
            $type instanceof Node\NullableType => '?' . self::show($type->type),
            $type instanceof Node\UnionType => implode('|', array_map(self::show(...), $type->types)),
            $type instanceof Node\IntersectionType => implode('&', array_map(self::show(...), $type->types)),
            $type instanceof Node\Identifier, $type instanceof Node\Name => $type->toString(),
            default => 'mixed',
        };
    }

    /** The type of a property in an error: before 8.5 `self` stays as it is written, and in a class without a name it still does. */
    public static function writeOf(PropertyDef $property): string
    {
        return self::write($property->type ?? throw new \LogicException($property->name), PHP_VERSION_ID < 80500 || str_starts_with($property->class->name, 'class@') ? null : $property->class);
    }

    /** A type as PHP writes it in its messages: the classes first, and those of `self` and `static` by their names. */
    public static function write(Node $type, ?ClassDef $self = null, ?ClassDef $static = null): string
    {
        $classes = [];
        $names = [];
        $add = static function (Node $part) use (&$add, &$classes, &$names, $self, $static): void {
            if ($part instanceof Node\NullableType) {
                $names['null'] = true;
                $add($part->type);
            } elseif ($part instanceof Node\UnionType) {
                array_map($add, $part->types);
            } elseif ($part instanceof Node\IntersectionType) {
                $classes[] = '(' . implode('&', array_map(static fn (Node $one) => self::write($one, $self, $static), $part->types)) . ')';
            } elseif ($part instanceof Node\Identifier || $part instanceof Node\Name) {
                $name = $part->toLowerString();
                if ($name === 'iterable') {
                    $classes[] = 'Traversable';
                    $names['array'] = true;
                } elseif ($part instanceof Node\Identifier && !in_array($name, ['self', 'parent'], true)) {
                    $names[$name] = true;
                } else {
                    $found = match ($name) {
                        'self' => $self?->node instanceof Node\Stmt\Trait_ ? null : $self?->name,
                        'parent' => $self?->parent?->name,
                        default => null,
                    };
                    $name === 'static' ? $names['static'] = true : $classes[] = $found === null ? $part->toString() : Program::shorten($found);
                }
            }
        };
        $add($type);
        if (isset($names['mixed'])) {
            return 'mixed';
        }
        if (isset($names['true'], $names['false'])) {
            $names['bool'] = true;
        }
        foreach (['static', 'callable', 'object', 'array', 'string', 'int', 'float', 'bool', 'false', 'true', 'void', 'never'] as $name) {
            if (isset($names[$name]) && !(isset($names['bool']) && ($name === 'false' || $name === 'true'))) {
                $classes[] = $name === 'static' && $static !== null ? $static->name : $name;
            }
        }
        $text = count($classes) === 1 && $type instanceof Node\IntersectionType ? substr($classes[0], 1, -1) : implode('|', $classes);
        return !isset($names['null']) ? $text : ($text === '' ? 'null' : (strpbrk($text, '|&') === false ? "?{$text}" : "{$text}|null"));
    }

    /** The name PHP gives a value in its messages. */
    public static function nameOf(mixed $value): string
    {
        return match (true) {
            $value instanceof Obj => Program::shorten($value->class),
            is_bool($value) => $value ? 'true' : 'false',
            is_resource($value) || gettype($value) === 'resource (closed)' => 'resource',
            default => get_debug_type($value),
        };
    }
}
