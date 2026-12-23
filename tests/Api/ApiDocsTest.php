<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Api\PhpOptions;
use TlaPhp\Api\Report;
use TlaPhp\Api\Result;
use TlaPhp\Api\SpecificationOptions;
use TlaPhp\Api\Step;
use TlaPhp\Api\Verdict;
use TlaPhp\Tla;

/** docs/api.md: its examples print what it says, and it names all that is public. */
final class ApiDocsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';
    private const array FILES = [
        'scenarios/Transfer.php' => 'tests/fixtures/scenarios/plain/Transfer.php',
        'src/Account.php' => 'tests/fixtures/php/Account.php',
        'specs/DieHard.tla' => 'tests/fixtures/check/DieHard.tla',
        'specs/DieHard.cfg' => 'tests/fixtures/check/DieHard.cfg',
    ];

    /** @return iterable<string, array{string, string}> each example after `<!-- api -->`, and the text after it */
    public static function provideExamples(): iterable
    {
        preg_match_all('/<!-- api -->\n```php\n(.*?)```\n\n```text\n(.*?)```/s', self::getPage(), $examples, PREG_SET_ORDER);
        self::assertCount(substr_count(self::getPage(), '<!-- api -->'), $examples);
        foreach ($examples as $index => [, $code, $printed]) {
            yield 'example ' . ($index + 1) => [$code, $printed];
        }
    }

    #[DataProvider('provideExamples')]
    public function testAnExamplePrintsWhatThePageSays(string $code, string $printed): void
    {
        $directory = sys_get_temp_dir() . '/tla-api-docs-' . bin2hex(random_bytes(6));
        $files = ['vendor/autoload.php' => '<?php return require ' . var_export((string) realpath(self::ROOT . '/vendor/autoload.php'), true) . ';', 'example.php' => "<?php\n{$code}"];
        foreach (self::FILES as $name => $from) {
            $files[$name] = (string) file_get_contents(self::ROOT . "/{$from}");
        }
        try {
            foreach ($files as $name => $text) {
                is_dir(dirname("{$directory}/{$name}")) || mkdir(dirname("{$directory}/{$name}"), recursive: true);
                file_put_contents("{$directory}/{$name}", $text);
            }
            $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', 'example.php'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $directory, ['XDEBUG_MODE' => 'off'] + getenv());
            self::assertIsResource($process);
            self::assertSame($printed, stream_get_contents($pipes[1]));
            self::assertSame(0, proc_close($process));
        } finally {
            foreach ([...array_keys($files), 'Counter.php'] as $name) {
                is_file("{$directory}/{$name}") && unlink("{$directory}/{$name}");
            }
            foreach (['vendor', 'scenarios', 'src', 'specs', ''] as $name) {
                is_dir("{$directory}/{$name}") && rmdir("{$directory}/{$name}");
            }
        }
    }

    public function testNamesAllThatIsPublic(): void
    {
        $page = self::getPage();
        foreach (Verdict::cases() as $case) {
            self::assertStringContainsString("\n| `{$case->name}` | ", $page);
        }
        foreach ([PhpOptions::class, SpecificationOptions::class, Report::class, Result::class, Step::class] as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                self::assertMatchesRegularExpression("/`(?:[^`]*, )?{$property->name}`/", $page, "{$class}::\${$property->name}");
            }
        }
    }

    /** What is public is marked, and does not lead to what is not. */
    public function testWhatIsPublicOnlySpeaksOfWhatIsPublic(): void
    {
        $classes = [Tla::class];
        foreach (glob(self::ROOT . '/src/Api/*.php') ?: [] as $file) {
            $classes[] = 'TlaPhp\Api\\' . basename($file, '.php');
        }
        self::assertGreaterThan(8, count($classes));
        foreach ($classes as $class) {
            $class = new \ReflectionClass($class);
            self::assertStringContainsString("\n * @api\n", (string) $class->getDocComment(), $class->name);
            $types = array_map(static fn (\ReflectionProperty $property) => $property->getType(), $class->getProperties(\ReflectionProperty::IS_PUBLIC));
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (!str_contains((string) $method->getDocComment(), '@internal')) {
                    array_push($types, $method->getReturnType(), ...array_map(static fn (\ReflectionParameter $parameter) => $parameter->getType(), $method->getParameters()));
                }
            }
            preg_match_all('/TlaPhp\\\\[\w\\\\]+/', implode(' ', $types), $names);
            self::assertSame([], array_values(array_diff($names[0], $classes)), $class->name);
        }
    }

    private static function getPage(): string
    {
        return (string) file_get_contents(self::ROOT . '/docs/api.md');
    }
}
