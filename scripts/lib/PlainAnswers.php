<?php

declare(strict_types=1);

namespace TlaPhp\Scripts;

/** What an answer has apart from random and momentary things, so that those of two runs can be compared. */
final class PlainAnswers
{
    private const array PATTERNS = [
        '/\bshop=(?!deleted)[^;]+/' => 'shop=ID',
        '/(expires=[^;]*|Max-Age=\d+);\s*/i' => '',
        '/\b\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d/' => 'TIME',
    ];

    /**
     * @param array{int, string, array<string, string>} $answer status, body and headers
     * @return array{int, string, array<string, string>}
     */
    public static function normalize(array $answer): array
    {
        [$status, $body, $headers] = $answer;
        unset($headers['date'], $headers['host'], $headers['connection'], $headers['x-powered-by'], $headers['content-length']);
        if (isset($headers['content-type'])) {
            $headers['content-type'] = str_replace(' ', '', strtolower($headers['content-type']));
        }
        ksort($headers);
        return [$status, self::clean($body), array_map(self::clean(...), $headers)];
    }

    public static function clean(string $text): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }
}
