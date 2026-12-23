<?php

declare(strict_types=1);

namespace TlaPhp\Scripts;

/** What an answer has apart from random and momentary things, so that those of two runs can be compared. */
final class LaravelAnswers
{
    private const array PATTERNS = [
        '/(=)eyJ[\w%=+-]+/' => '$1X',
        '/(name="_token" value=")[^"]*"/' => '$1TOKEN"',
        '/(expires=[^;]*|Max-Age=\d+);\s*/i' => '',
        '/"\d+\|\w{40,}"/' => '"TOKEN"',
        '/\b\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+Z)?/' => 'TIME',
        '~<p>20\d\d ~' => '<p>YEAR ',
        '/\bin \d+ ?ms\b/' => 'in N ms',
        '/rendered in \d+ms/' => 'rendered',
    ];

    /**
     * @param array{int, string, array<string, string>} $answer status, body and headers
     * @return array{int, string, array<string, string>}
     */
    public static function normalize(array $answer): array
    {
        [$status, $body, $headers] = $answer;
        unset($headers['date'], $headers['expires'], $headers['last-modified'], $headers['x-ratelimit-reset'], $headers['retry-after']);
        ksort($headers);
        return [$status, self::clean($body), array_map(self::clean(...), $headers)];
    }

    /**
     * @param array<string, list<array<string, ?string>>> $rows
     * @return array<string, list<array<string, ?string>>>
     */
    public static function normalizeRows(array $rows): array
    {
        foreach ($rows as $table => $list) {
            foreach ($list as $index => $row) {
                foreach ($row as $column => $value) {
                    $rows[$table][$index][$column] = $value === null ? null : ($column === 'token' && strlen($value) === 64 && $table === 'personal_access_tokens' && $index > 2 || $column === 'remember_token' ? 'RANDOM' : ($column === 'id' && $table === 'notifications' ? 'UUID' : self::clean($value)));
                }
            }
        }
        return $rows;
    }

    private static function clean(string $text): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }
}
