<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Eval\AnySetValue;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\EnumSetValue;
use TlaPhp\Value\Family;
use TlaPhp\Value\FunctionSetValue;
use TlaPhp\Value\FunctionValue;
use TlaPhp\Value\InfiniteSetValue;
use TlaPhp\Value\IntervalValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\PowerSetValue;
use TlaPhp\Value\ProductSetValue;
use TlaPhp\Value\RecordSetValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SeqSetValue;
use TlaPhp\Value\SetOperationValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\UnionSetValue;
use TlaPhp\Value\Value;

/**
 * Turns states into compact strings and back, for states that workers send to
 * the parent process. Values become nested arrays of scalars, without the
 * caches the objects carry (keys, membership indexes): integers, booleans and
 * strings stand for themselves, other values are tagged arrays. Lazy values
 * that rarely appear in a state are serialized as objects.
 */
final class StateCodec
{
    private const MODEL = 0;
    private const TUPLE = 1;
    private const RECORD = 2;
    private const FUNCTION = 3;
    private const SET = 4;
    private const INTERVAL = 5;
    private const OBJECT = 6;
    /** The classes that data from a file may hold. */
    private const array CLASSES = [
        BoolValue::class, EnumSetValue::class, Family::class, FunctionSetValue::class, FunctionValue::class, InfiniteSetValue::class, IntervalValue::class,
        IntValue::class, ModelValue::class, PowerSetValue::class, ProductSetValue::class, RecordSetValue::class, RecordValue::class, SeqSetValue::class,
        SetOperationValue::class, StringValue::class, TupleValue::class, UnionSetValue::class, AnySetValue::class,
    ];

    /** @var array{allowed_classes: bool|list<class-string>} */
    private static array $options = ['allowed_classes' => true];

    /** What is decoded comes from this process and its workers, unless a checkpoint was read. A list of classes makes each call slower. */
    public static function readsFiles(bool $readsFiles): void
    {
        self::$options = ['allowed_classes' => $readsFiles ? self::CLASSES : true];
    }

    /** @param array<string, Value> $state */
    public static function encode(array $state): string
    {
        $encoded = [];
        foreach ($state as $name => $value) {
            $encoded[$name] = self::encodeValue($value);
        }
        return serialize($encoded);
    }

    /** @return array<string, Value> */
    public static function decode(string $data): array
    {
        $state = [];
        foreach (unserialize($data, self::$options) as $name => $value) {
            $state[$name] = self::decodeValue($value);
        }
        return $state;
    }

    private static function encodeValue(Value $value): mixed
    {
        return match ($value::class) {
            IntValue::class => $value->value,
            BoolValue::class => $value->value,
            StringValue::class => $value->value,
            ModelValue::class => [self::MODEL, $value->name],
            TupleValue::class => [self::TUPLE, array_map(self::encodeValue(...), $value->elements)],
            RecordValue::class => [self::RECORD, array_map(self::encodeValue(...), $value->fields)],
            FunctionValue::class => [self::FUNCTION, array_map(self::encodeValue(...), $value->domain), array_map(self::encodeValue(...), $value->values)],
            EnumSetValue::class => [self::SET, array_map(self::encodeValue(...), $value->getElements())],
            IntervalValue::class => [self::INTERVAL, $value->low, $value->high],
            default => [self::OBJECT, $value],
        };
    }

    private static function decodeValue(mixed $value): Value
    {
        if (is_int($value)) {
            return IntValue::of($value);
        }
        if (is_bool($value)) {
            return BoolValue::of($value);
        }
        if (is_string($value)) {
            return new StringValue($value);
        }
        /** @var array<int, mixed> $value */
        return match ($value[0]) {
            self::MODEL => new ModelValue($value[1]),
            self::TUPLE => new TupleValue(array_map(self::decodeValue(...), $value[1])),
            self::RECORD => new RecordValue(array_map(self::decodeValue(...), $value[1])),
            self::FUNCTION => new FunctionValue(array_map(self::decodeValue(...), $value[1]), array_map(self::decodeValue(...), $value[2])),
            self::SET => new EnumSetValue(array_map(self::decodeValue(...), $value[1])),
            self::INTERVAL => new IntervalValue($value[1], $value[2]),
            default => $value[1],
        };
    }
}
