<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/** Shows TLA+ values as the PHP values they stand for. */
final class PhpValue
{
    /**
     * The value for JSON: enum cases as "Status::Open", maps as objects.
     *
     * @param Type|null $type null when it is not declared
     */
    public static function toJson(Value $value, ?Type $type): mixed
    {
        return match (true) {
            $value instanceof IntValue, $value instanceof BoolValue => $value->value,
            $value instanceof ModelValue => null,
            $value instanceof StringValue => $type?->kind === Kind::Enum ? "{$type->enum?->shortName}::{$value->value}" : $value->value,
            $value instanceof FunctionLike && self::isMap($value, $type) => (object) self::readMap($value, static fn (Value $item) => self::toJson($item, $type?->value)),
            $value instanceof FunctionLike => array_map(static fn (Value $item) => self::toJson($item, $type?->value), $value->getPairs()[1]),
            default => Values::format($value),
        };
    }

    /** The value as PHP code. */
    public static function toCode(Value $value, ?Type $type): string
    {
        if ($value instanceof ModelValue) {
            return 'null';
        }
        if ($value instanceof BoolValue) {
            return $value->value ? 'true' : 'false';
        }
        if ($value instanceof StringValue) {
            return $type?->kind === Kind::Enum ? "{$type->enum?->shortName}::{$value->value}" : ($value->value === '$this' ? '$this' : var_export($value->value, true));
        }
        if ($value instanceof FunctionLike && self::isMap($value, $type)) {
            $items = [];
            foreach (self::readMap($value, static fn (Value $item) => self::toCode($item, $type?->value)) as $key => $item) {
                $items[] = var_export($key, true) . " => {$item}";
            }
            return '[' . implode(', ', $items) . ']';
        }
        if ($value instanceof FunctionLike) {
            return '[' . implode(', ', array_map(static fn (Value $item) => self::toCode($item, $type?->value), $value->getPairs()[1])) . ']';
        }
        return Values::format($value);
    }

    private static function isMap(FunctionLike $value, ?Type $type): bool
    {
        return $type?->kind === Kind::Map || ($type?->kind !== Kind::List && !$value instanceof TupleValue);
    }

    /** @return array<int|string, mixed> */
    private static function readMap(FunctionLike $value, \Closure $read): array
    {
        [$keys, $values] = $value->getPairs();
        $map = [];
        foreach ($keys as $index => $key) {
            $map[$key instanceof IntValue || $key instanceof StringValue ? $key->value : Values::format($key)] = $read($values[$index]);
        }
        return $map;
    }
}
