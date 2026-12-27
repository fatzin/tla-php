<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node;

/** What the PHPDoc of a method says that it returns, when that is more than its PHP type does. */
final readonly class Promise
{
    private function __construct(private Type $type)
    {
    }

    /** Null when the PHPDoc says no more than PHP itself checks, or something that is not known here. */
    public static function read(Node\FunctionLike $method): ?self
    {
        $text = DocTypeParser::findTag($method->getDocComment()?->getText(), 'return');
        $type = $text === null ? null : DocTypeParser::parse($text, static fn () => null);
        return $type !== null && self::saysMore($type) ? new self($type) : null;
    }

    private static function saysMore(Type $type): bool
    {
        return $type->isArray() || $type->min !== null || $type->max !== null || $type->values !== null || $type->nonEmpty;
    }

    public function isKept(mixed $value): bool
    {
        return self::isOf($value, $this->type);
    }

    private static function isOf(mixed $value, Type $type): bool
    {
        if ($value === null) {
            return $type->nullable;
        }
        if ($type->values !== null && !in_array($value, $type->values, true)) {
            return false;
        }
        return match ($type->kind) {
            Kind::Int => is_int($value) && ($type->min === null || $value >= $type->min) && ($type->max === null || $value <= $type->max),
            Kind::String => is_string($value) && (!$type->nonEmpty || $value !== ''),
            Kind::Bool => is_bool($value),
            Kind::List, Kind::Map => is_array($value) && (!$type->nonEmpty || $value !== []) && ($type->kind === Kind::Map || array_is_list($value)) && self::holdsOnly($value, $type),
            default => true,
        };
    }

    /** @param array<mixed> $array */
    private static function holdsOnly(array $array, Type $type): bool
    {
        foreach ($array as $key => $item) {
            // PHP makes an integer of the key '1'.
            $isKey = $type->key === null || ($type->key->kind === Kind::String && is_int($key) ? self::isOf((string) $key, $type->key) : self::isOf($key, $type->key));
            if (!$isKey || ($type->value !== null && !self::isOf($item, $type->value))) {
                return false;
            }
        }
        return true;
    }

    public function __toString(): string
    {
        return (string) $this->type;
    }
}
