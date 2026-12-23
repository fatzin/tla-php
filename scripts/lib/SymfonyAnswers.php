<?php

declare(strict_types=1);

namespace TlaPhp\Scripts;

/** What an answer has apart from random and momentary things, so that those of two runs can be compared. */
final class SymfonyAnswers
{
    private const array PATTERNS = [
        '/(PHPSESSID=)[\w,-]+/' => '$1X',
        '/(value=")(?:[\w-]+\.[\w-]+\.[\w-]+|[\w-]{43,})"/' => '$1TOKEN"',
        '/(expires=[^;]*|Max-Age=\d+);\s*/i' => '',
        '~genid(..?)/[0-9a-f]{20}~' => 'genid$1/X',
    ];

    /**
     * @param array{int, string, array<string, string>} $answer status, body and headers
     * @return array{int, string, array<string, string>}
     */
    public static function normalize(array $answer): array
    {
        [$status, $body, $headers] = $answer;
        unset($headers['date'], $headers['expires'], $headers['last-modified']);
        if (str_contains($body, 'genid')) {
            unset($headers['etag']);
        }
        ksort($headers);
        $clean = static fn (string $text): string => (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
        return [$status, $clean($body), array_map($clean, $headers)];
    }
}
