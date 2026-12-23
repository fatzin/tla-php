<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/**
 * Strings as TLC has them: a sequence of UTF-16 units, so `Len("é")` is 1 and `Len("😀")` is 2. Here they are UTF-8.
 * One half of a pair, which SubSeq can leave, is written with the three bytes that UTF-8 would have for it.
 */
final class Text
{
    private const string HALF = '/\xED[\xA0-\xBF][\x80-\xBF]/';
    private const int MAX_KNOWN = 10000;
    /** @var array<array-key, bool> whether each text lately compared is ASCII: the strings of a specification are few, and sorted often */
    private static array $isKnownAscii = [];

    public static function getLength(string $text): int
    {
        return self::isAscii($text) ? strlen($text) : count(self::split($text));
    }

    /** @param int $from the first unit, from 0 */
    public static function cut(string $text, int $from, int $length): string
    {
        return self::isAscii($text) ? substr($text, $from, $length) : self::join(array_slice(self::split($text), $from, $length));
    }

    /** One text after the other, where two halves make a pair again. */
    public static function append(string $left, string $right): string
    {
        return self::isAscii($right) || !self::hasHalf($left) || !self::hasHalf($right) ? $left . $right : self::join([...self::split($left), ...self::split($right)]);
    }

    /** @return list<string> each unit as a text of its own */
    public static function getUnits(string $text): array
    {
        return self::isAscii($text) ? ($text === '' ? [] : str_split($text)) : array_map(static fn (int $unit) => self::join([$unit]), self::split($text));
    }

    /** By UTF-16 units. Bytes give another order where one text has a pair, and the other one of the last units there are. */
    public static function compare(string $left, string $right): int
    {
        if (count(self::$isKnownAscii) > self::MAX_KNOWN) {
            self::$isKnownAscii = [];
        }
        if ((self::$isKnownAscii[$left] ??= self::isAscii($left)) || (self::$isKnownAscii[$right] ??= self::isAscii($right))) {
            return strcmp($left, $right) <=> 0;
        }
        [$left, $right] = [self::split($left), self::split($right)];
        foreach ($left as $index => $unit) {
            if ($unit !== ($right[$index] ?? -1)) {
                return $unit <=> ($right[$index] ?? -1);
            }
        }
        return count($left) <=> count($right);
    }

    /** What can be printed: Java writes a half as `?`. */
    public static function show(string $text): string
    {
        return self::hasHalf($text) ? (string) preg_replace(self::HALF, '?', $text) : $text;
    }

    private static function isAscii(string $text): bool
    {
        return preg_match('/[\x80-\xFF]/', $text) === 0;
    }

    private static function hasHalf(string $text): bool
    {
        return preg_match(self::HALF, $text) === 1;
    }

    /** @return list<int> */
    private static function split(string $text): array
    {
        preg_match_all('/[\x00-\x7F]|[\xC0-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF7][\x80-\xBF]{3}|[\x80-\xFF]/', $text, $match);
        $units = [];
        foreach ($match[0] as $character) {
            $first = ord($character[0]);
            $code = match (strlen($character)) {
                1 => $first,
                2 => ($first & 0x1F) << 6 | ord($character[1]) & 0x3F,
                3 => ($first & 0x0F) << 12 | (ord($character[1]) & 0x3F) << 6 | ord($character[2]) & 0x3F,
                default => ($first & 0x07) << 18 | (ord($character[1]) & 0x3F) << 12 | (ord($character[2]) & 0x3F) << 6 | ord($character[3]) & 0x3F,
            };
            if ($code < 0x10000) {
                $units[] = $code;
            } else {
                array_push($units, 0xD800 | $code - 0x10000 >> 10, 0xDC00 | $code - 0x10000 & 0x3FF);
            }
        }
        return $units;
    }

    /** @param list<int> $units */
    private static function join(array $units): string
    {
        $text = '';
        for ($i = 0; isset($units[$i]); $i++) {
            $code = $units[$i];
            if (($code & 0xFC00) === 0xD800 && isset($units[$i + 1]) && ($units[$i + 1] & 0xFC00) === 0xDC00) {
                $code = 0x10000 + (($code & 0x3FF) << 10 | $units[++$i] & 0x3FF);
            }
            $text .= match (true) {
                $code < 0x80 => chr($code),
                $code < 0x800 => chr(0xC0 | $code >> 6) . chr(0x80 | $code & 0x3F),
                $code < 0x10000 => chr(0xE0 | $code >> 12) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F),
                default => chr(0xF0 | $code >> 18) . chr(0x80 | $code >> 12 & 0x3F) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F),
            };
        }
        return $text;
    }
}
