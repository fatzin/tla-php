<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

/**
 * What Laravel 13.48 answered when the checks of the fixtures `laravel-*` ran on it, with MySQL 8.4 and Redis 7: `answers/X.json` holds
 * the answers of the classes of `scenarios/X.php`, and the stand-ins must say the same. A key that begins with "!" is a remark, not an answer.
 * Faker is not installed there: what its formatters do is written down from its documentation, and its values are never part of an answer.
 */
final class LaravelRealAnswersTest extends TestCase
{
    /** @return iterable<string, array{string, string, array<mixed>}> */
    public static function provideAnswers(): iterable
    {
        foreach (glob(__DIR__ . '/../fixtures/scenarios/laravel-*/answers/*.json') ?: [] as $answers) {
            $file = dirname($answers, 2) . '/scenarios/' . basename($answers, '.json') . '.php';
            foreach (json_decode((string) file_get_contents($answers), true, flags: JSON_THROW_ON_ERROR) as $name => $expected) {
                yield basename(dirname($answers, 2)) . '/' . $name => [$file, $name, $expected];
            }
        }
    }

    /** @param array<mixed> $expected */
    #[DataProvider('provideAnswers')]
    public function testAnswersAsLaravelDoes(string $file, string $name, array $expected): void
    {
        [$stdout, $stderr] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        (new Application($stdout, $stderr))->run(['php', $file, '--class', $name, '--json']);
        $text = (string) stream_get_contents($stdout, offset: 0);
        $scenario = json_decode($text, true)['scenarios'][0] ?? [];
        foreach ([...($scenario['errors'] ?? []), $scenario['problem'] ?? null] as $problem) {
            if (preg_match('/RESULT (.*)$/s', $problem['message'] ?? '', $match) === 1) {
                self::assertSame(self::plain($expected), self::plain(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)));

                return;
            }
        }
        self::fail("No answer: {$text}" . stream_get_contents($stderr, offset: 0));
    }

    /**
     * Without the remarks, and with the keys in one order: JSON objects have none.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function plain(array $values): array
    {
        $plain = [];
        foreach ($values as $key => $value) {
            if (!str_starts_with((string) $key, '!')) {
                $plain[$key] = is_array($value) ? self::plain($value) : $value;
            }
        }
        array_is_list($plain) || ksort($plain);

        return $plain;
    }
}
