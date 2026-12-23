<?php

declare(strict_types=1);

namespace TlaPhp\Scripts;

/** What an answer has apart from random and momentary things, so that those of two runs can be compared. */
final class PlainAnswers
{
    /** The tables that are compared: of the shop without a framework, and of the one in each framework. */
    public const array PLAIN_TABLES = ['users', 'products', 'coupons', 'redemptions'];
    public const array TABLES = ['products', 'sales', 'users', 'orders', 'order_lines'];
    private const array PATTERNS = [
        '/\b(shop|PHPSESSID|ci_session|CAKEPHP|csrf_cookie_name|csrfToken|_csrf)=(?!deleted)[^;]+/' => '$1=ID',
        '/(<input type="hidden" name="[\w-]+" value=")[^"]+/' => '$1TOKEN',
        '/(<meta name="csrf[\w-]*" content=")[^"]+/' => '$1TOKEN',
        '~(\$2y\$\d\d\$)[./\w]{53}~' => '$1HASH',
        '/(expires=[^;]*|Max-Age=\d+);\s*/i' => '',
        '/\b[A-Z][a-z]{2}, \d\d [A-Z][a-z]{2} (?!1970|1981)\d{4} \d\d:\d\d:\d\d GMT/' => 'TIME',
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

    /**
     * The cases of all applications, and those that one framework has of its own.
     *
     * @return array<string, string>
     */
    public static function readCases(string $directory, string $app = ''): array
    {
        $own = "{$directory}/{$app}/cases.php";
        return (require "{$directory}/cases.php") + ($app !== '' && is_file($own) ? require $own : []);
    }

    /**
     * One line for each answer and each row. The tables of "start" are those before a case, and a case has only the ones that it changed.
     *
     * @param array<string, array<string, list<mixed>>> $cases
     */
    public static function write(array $cases): string
    {
        $encode = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $list = static fn (array $lines): string => $lines === [] ? '[]' : "[\n            " . implode(",\n            ", array_map($encode, $lines)) . "\n        ]";
        $texts = [];
        foreach ($cases as $name => $case) {
            $texts[] = "    {$encode($name)}: {\n" . implode(",\n", array_map(static fn (string $part, array $lines) => "        {$encode($part)}: {$list($lines)}", array_keys($case), $case)) . "\n    }";
        }
        return "{\n" . implode(",\n", $texts) . "\n}\n";
    }

    /** @return array<string, array{answers: list<array<mixed>>, rows: array<string, list<array<string, ?string>>>}> what write() wrote, by case, with every table */
    public static function read(string $file): array
    {
        $cases = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $start = $cases['start'];
        unset($cases['start']);
        return array_map(static fn (array $case) => ['answers' => $case['answers'], 'rows' => array_replace($start, array_diff_key($case, ['answers' => 1]))], $cases);
    }
}
