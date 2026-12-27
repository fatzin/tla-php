<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/**
 * What the real programs answered when they ran the checks of three fixtures: `laravel-answers` (Laravel 13.48 with MySQL 8.4 and Redis 7),
 * `doctrine-answers` (Doctrine ORM 3.8 and the Gedmo extensions, by its `record.php`) and `pdo-answers` (PDO with MySQL 8.4). The stand-ins must say the same. A key that begins with "!" is a remark, not an answer.
 */
final class RealAnswersTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/scenarios';

    /** Where the stand-ins differ, which docs/scenarios.md says. */
    private const array DIFFERENT = [
        'ArrayStore/k07b_lock_expiry/owned after expiry' => false,
        'E10_Exceptions/unknown table' => ['Illuminate\Database\QueryException', '42S02', 1146, "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'n"],
    ];

    /** @return iterable<string, array{string, string, array<mixed>}> */
    public static function provideLaravel(): iterable
    {
        yield from self::answersOf('laravel-answers');
    }

    /** @return iterable<string, array{string, string, array<mixed>}> */
    public static function provideDoctrine(): iterable
    {
        yield from self::answersOf('doctrine-answers');
    }

    /** @return iterable<string, array{string, string, array<mixed>}> */
    private static function answersOf(string $fixture): iterable
    {
        $answers = json_decode((string) file_get_contents(self::FIXTURES . "/{$fixture}/answers.json"), true, flags: JSON_THROW_ON_ERROR);
        foreach (glob(self::FIXTURES . "/{$fixture}/scenarios/*.php") ?: [] as $file) {
            preg_match_all('/^#\[Scenario.*\]\nfinal class (\w+)/m', (string) file_get_contents($file), $found);
            foreach ($found[1] as $name) {
                yield $name => [$file, $name, $answers[$name] ?? $answers[lcfirst($name)]];
            }
        }
    }

    /** @param array<mixed> $expected */
    #[DataProvider('provideLaravel')]
    public function testAnswersAsLaravelDoes(string $file, string $name, array $expected): void
    {
        self::assertAnswers($expected, $file, $name);
    }

    /** @param array<mixed> $expected */
    #[DataProvider('provideDoctrine')]
    public function testAnswersAsDoctrineDoes(string $file, string $name, array $expected): void
    {
        self::assertAnswers($expected, $file, $name);
        self::assertAnswers($expected, $file, $name, '--database', 'postgres');
    }

    /** @param array<mixed> $expected */
    private static function assertAnswers(array $expected, string $file, string $name, string ...$options): void
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        (new Application($stdout, $stderr))->run(['php', $file, '--class', $name, '--json', ...$options]);
        $text = (string) stream_get_contents($stdout, offset: 0);
        $scenario = json_decode($text, true)['scenarios'][0] ?? [];
        foreach ([...($scenario['errors'] ?? []), $scenario['problem'] ?? null] as $problem) {
            if (preg_match('/RESULT (.*)$/s', $problem['message'] ?? '', $match) === 1) {
                self::assertSame(self::plain($expected, $name), self::plain(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR), $name));

                return;
            }
        }
        self::fail("No answer: {$text}" . stream_get_contents($stderr, offset: 0));
    }

    public function testAnswersAsPdoAndMySqlDo(): void
    {
        $file = __DIR__ . '/../fixtures/scenarios/pdo-answers/scenarios/Pdo.php';
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $exitCode = (new Application($stdout, $stderr))->run(['php', $file]);
        $text = (string) stream_get_contents($stdout, offset: 0);
        self::assertSame(0, $exitCode, $text . stream_get_contents($stderr, offset: 0));
        // Those that only read are told that they changed nothing.
        self::assertSame(substr_count((string) file_get_contents($file), '#[Scenario]'), preg_match_all('/^No (other )?error found/m', $text));
    }

    /**
     * Without the remarks, and with the keys in one order: JSON objects have none.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function plain(array $values, string $path): array
    {
        $plain = [];
        foreach ($values as $key => $value) {
            if (!str_starts_with((string) $key, '!')) {
                $plain[$key] = self::DIFFERENT["{$path}/{$key}"] ?? (is_array($value) ? self::plain($value, "{$path}/{$key}") : $value);
            }
        }
        array_is_list($plain) || ksort($plain);

        return $plain;
    }
}
