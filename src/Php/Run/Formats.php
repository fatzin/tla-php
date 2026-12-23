<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;
use PhpParser\Node\Scalar;

/** What sprintf() does with values that are no plain ones, and where PHP makes no call for it. */
final class Formats
{
    /**
     * A format and its values with objects and resources converted as each place wants them.
     *
     * @param list<mixed> $values
     * @return array{string, list<mixed>}
     */
    public static function fit(Interpreter $interpreter, string $format, array $values): array
    {
        $isOdd = static fn (mixed $value) => $value instanceof Obj || Interpreter::isResource($value);
        if (array_filter($values, $isOdd) === [] || preg_match('/%[^%a-zA-Z]*\*/', $format) === 1) {
            return [$format, $values];
        }
        $next = 0;
        $fitted = [];
        $isWhole = true;
        $text = preg_replace_callback("/%(?:%|(\\d+\\\$)?((?:[-+ 0]|'.)*)(\\d*(?:\\.\\d*)?)l?([a-zA-Z]))/s", static function (array $match) use ($interpreter, $values, $isOdd, &$next, &$fitted, &$isWhole): string {
            if ($match[0] === '%%') {
                return '%%';
            }
            $index = $match[1] === '' ? $next++ : (int) $match[1] - 1;
            if (!array_key_exists($index, $values)) {
                $isWhole = false;
                return '';
            }
            $value = $values[$index];
            $fitted[] = $isOdd($value) ? $interpreter->castTo(match (true) {
                $match[4] === 's' => 'string',
                stripos('efgh', $match[4]) !== false => 'float',
                default => 'int',
            }, $value) : $value;
            return '%' . count($fitted) . "\${$match[2]}{$match[3]}{$match[4]}";
        }, $format);
        return $isWhole && $text !== null ? [$text, $fitted] : [$format, $values];
    }

    /**
     * The parts of a format for which PHP writes the text without a call: only %s and %d, one for each value.
     *
     * @return list<string>|null texts and places by turns
     */
    public static function split(?Node $format, int $count): ?array
    {
        if (PHP_VERSION_ID < 80400 || !$format instanceof Scalar\String_ || strlen($format->value) >= 256 || preg_match('/^(?:[^%]|%[sd%])*$/D', $format->value) !== 1) {
            return null;
        }
        $parts = preg_split('/%([sd%])/', $format->value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $places = array_filter($parts, static fn (string $part, int $index) => $index % 2 === 1 && $part !== '%', ARRAY_FILTER_USE_BOTH);
        return count($places) === $count ? $parts : null;
    }

    /**
     * @param list<string> $parts
     * @param list<mixed> $values
     */
    public static function join(Interpreter $interpreter, array $parts, array $values): string
    {
        $text = '';
        foreach ($parts as $index => $part) {
            $text .= match (true) {
                $index % 2 === 0 => $part,
                $part === '%' => '%',
                $part === 's' => $interpreter->toString(array_shift($values)),
                default => (string) $interpreter->castTo('int', array_shift($values)),
            };
        }
        return $text;
    }
}
