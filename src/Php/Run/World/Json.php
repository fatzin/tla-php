<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** What SQL does with the documents in JSON columns. */
final class Json
{
    public const array FUNCTIONS = ['->', '->>', '@>', 'json_extract', 'json_unquote', 'json_value', 'json_contains', 'json_length', 'json_set', 'json_remove', 'jsonb_set', 'jsonb_array_length', 'json_array_length', 'jsonb_contains'];

    /** @param list<mixed> $values none of them null, but for what is written */
    public static function call(string $name, array $values): mixed
    {
        $document = self::read($values[0]);
        switch ($name) {
            case '->':
            case '->>':
                [$isThere, $found] = self::find($document, Sql::$isPostgres ? [is_int($values[1]) ? $values[1] : (string) $values[1]] : self::path((string) $values[1]));
                return $name === '->' ? ($isThere ? ColumnType::toJson($found) : null) : ($isThere && !(Sql::$isPostgres && $found === null) ? self::toText($found) : null);
            case 'json_extract':
                if (count($values) > 2) {
                    throw new NotModelled('JSON_EXTRACT() with several paths is not modelled');
                }
                [$isThere, $found] = self::find($document, self::path((string) $values[1]));
                return $isThere ? ColumnType::toJson($found) : null;
            case 'json_unquote':
                return is_string($values[0]) && str_starts_with($values[0], '"') ? self::toText($document) : $values[0];
            case 'json_value':
                // What a document is when it is compared with something else.
                return is_bool($document) ? (int) $document : ($document === null || is_array($document) || $document instanceof \stdClass ? $values[0] : $document);
            case 'json_contains':
                [$isThere, $found] = self::find($document, isset($values[2]) ? self::path((string) $values[2]) : []);
                return $isThere ? (int) self::contains($found, self::read($values[1])) : null;
            case '@>':
                return (int) self::contains($document, self::read($values[1]));
            case 'json_length':
            case 'jsonb_array_length':
            case 'json_array_length':
                [$isThere, $found] = self::find($document, isset($values[1]) ? self::path((string) $values[1]) : []);
                return $isThere ? ($found instanceof \stdClass ? count(get_object_vars($found)) : (is_array($found) ? count($found) : 1)) : null;
            case 'json_set':
                for ($i = 1; $i + 1 < count($values); $i += 2) {
                    $document = self::put($document, self::path((string) $values[$i]), $values[$i + 1]);
                }
                return ColumnType::toJson($document);
            case 'jsonb_set':
                return ColumnType::toJson(self::put($document, explode(',', trim((string) $values[1], '{}')), self::read($values[2])));
            case 'json_remove':
                $keys = self::path((string) $values[1]);
                $last = array_pop($keys);
                [$isThere, $parent] = self::find($document, $keys);
                if ($isThere && $parent instanceof \stdClass) {
                    unset($parent->{(string) $last});
                } elseif ($isThere && is_array($parent) && is_int($last)) {
                    throw new NotModelled('JSON_REMOVE() of an item of a list is not modelled');
                }
                return ColumnType::toJson($document);
        }
        throw new NotModelled("The SQL function {$name}() is not modelled");
    }

    private static function read(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value instanceof Decimal ? (float) (string) $value : $value;
        }
        $document = json_decode($value);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw Sql::$isPostgres ? Postgres::isNoValue('json', $value) : new DatabaseFailure('range', 'SQLSTATE[22032]: <<Unknown error>>: 3141 Invalid JSON text in argument 1 to function json_extract: "Invalid value." at position 0.', '22032');
        }
        return $document;
    }

    private static function toText(mixed $value): string
    {
        return is_string($value) ? $value : ColumnType::toJson($value);
    }

    /** @return list<string|int> the keys of `$.items[0]."first name"` */
    private static function path(string $path): array
    {
        if (preg_match('/^\$(?:\.(?:\w+|"(?:[^"\\\\]|\\\\.)*")|\[\d+\])*$/u', $path) !== 1) {
            throw new NotModelled("The JSON path {$path} is not modelled");
        }
        preg_match_all('/\.(\w+)|\."((?:[^"\\\\]|\\\\.)*)"|\[(\d+)\]/u', $path, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        return array_map(static fn (array $match): string|int => $match[1] ?? ($match[2] !== null ? stripslashes($match[2]) : (int) $match[3]), $matches);
    }

    /** @param list<string|int> $keys @return array{bool, mixed} whether there is something, and what */
    private static function find(mixed $document, array $keys): array
    {
        foreach ($keys as $key) {
            if ($document instanceof \stdClass && is_string($key) && property_exists($document, $key)) {
                $document = $document->{$key};
            } elseif (is_array($document) && is_int($key) && array_key_exists($key, $document)) {
                $document = $document[$key];
            } else {
                return [false, null];
            }
        }
        return [true, $document];
    }

    /** @param list<string|int> $keys */
    private static function put(mixed $document, array $keys, mixed $value): mixed
    {
        if ($keys === []) {
            return $value instanceof Decimal ? (float) (string) $value : $value;
        }
        $key = array_shift($keys);
        if ($document instanceof \stdClass) {
            // A way that is not there is only made for its last part.
            if ($keys === [] || property_exists($document, (string) $key)) {
                $document->{(string) $key} = self::put($document->{(string) $key} ?? null, $keys, $value);
            }
        } elseif (is_array($document) && is_numeric($key)) {
            if ($keys === [] || array_key_exists((int) $key, $document)) {
                $document[min((int) $key, count($document))] = self::put($document[(int) $key] ?? null, $keys, $value);
            }
        }
        return $document;
    }

    private static function contains(mixed $whole, mixed $part): bool
    {
        if ($whole instanceof \stdClass) {
            if (!$part instanceof \stdClass) {
                return false;
            }
            foreach (get_object_vars($part) as $key => $value) {
                if (!property_exists($whole, (string) $key) || !self::contains($whole->{(string) $key}, $value)) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($whole)) {
            foreach (is_array($part) ? $part : [$part] as $value) {
                if (array_filter($whole, static fn (mixed $one) => self::contains($one, $value)) === []) {
                    return false;
                }
            }
            return true;
        }
        return (is_int($whole) || is_float($whole)) && (is_int($part) || is_float($part)) ? $whole == $part : $whole === $part;
    }
}
