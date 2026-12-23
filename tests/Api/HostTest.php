<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Api\PhpOptions;
use TlaPhp\Host;
use TlaPhp\Tla;

/** A check inside of another program: it prints nothing, changes nothing, and answers the same whatever that program did before. */
final class HostTest extends TestCase
{
    private const string PROGRAM = __DIR__ . '/../fixtures/api/program.php';
    private const string GROWING = __DIR__ . '/../fixtures/api/Growing.php';

    /**
     * Static properties that a check may leave as they are: what is kept there is the same for every check. One that
     * depends on what is checked belongs to Host::STATE.
     */
    private const array KEPT = [
        // Tables and objects that are made once.
        'Eval\BundledOverrides::cache', 'Eval\Source\Loader::usesFiles', 'Eval\StandardModules::cache', 'Php\Run\AssertText::compiled', 'Php\Run\Deprecations::ofPhp', 'Php\Run\Disk::functions', 'Php\Run\English::letters', 'Php\Run\HostNames::constants', 'Php\Run\HostNames::functions', 'Php\Run\HostObjects::functions',
        'Php\Run\HostObjects::names', 'Php\Run\Natives::kinds', 'Php\Run\Settings::known', 'Php\Run\World\Collation::keys', 'Php\Run\World\Collation::weights', 'Value\BoolValue::false', 'Value\BoolValue::true', 'Value\IntValue::small', 'Value\Shape::comparable', 'Value\Text::isKnownAscii',
        // Of `tla prove`.
        'Proof\Term::all', 'Proof\Term::count', 'Proof\Term::free', 'Proof\Term::integers',
        // Of a whole program that runs as on the command line, which no check does.
        'Php\Run\AssertText::source', 'Php\Run\Disk::count', 'Php\Run\Disk::filters', 'Php\Run\Disk::protocols', 'Php\Run\Handle::free', 'Php\Run\Handle::highest', 'Php\Run\Handle::looked', 'Php\Run\Handle::measure', 'Php\Run\Handle::numbers',
        'Php\Run\Handle::owners', 'Php\Run\Handle::unsure', 'Php\Run\Network::kept', 'Php\Run\UserStream::isBroken', 'Php\Run\UserStream::lacks', 'Php\Run\UserStream::last',
        // Only bin/tla sets it.
        'Cli\CommandName::name',
    ];

    /** @return array<mixed> what the program prints, which is one line and nothing else */
    private static function runProgram(string $what, string $detail = '', string $rest = '', string $disabled = ''): array
    {
        $command = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'error_reporting=-1', '-d', 'memory_limit=700M', '-d', "disable_functions={$disabled}", self::PROGRAM, $what, $detail];
        $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, sys_get_temp_dir(), ['XDEBUG_MODE' => 'off'] + getenv());
        self::assertIsResource($process);
        $printed = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), $printed);
        self::assertStringEndsWith("\n{$rest}", $printed);
        $line = substr($printed, 0, strlen($printed) - strlen($rest));
        self::assertSame(1, substr_count($line, "\n"), $printed);
        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testTheSettingsOfTheProgramChangeNothingAndStayAsTheyAre(): void
    {
        $plain = self::runProgram('plain');
        self::assertSame('violated', $plain[0]);
        self::assertStringContainsString('no constant not in the list no function 0.1 0.33333333333333 0 1 00 1.5 é', $plain[1]);
        self::assertSame($plain, self::runProgram('own-settings'));
    }

    /** @return iterable<string, array{string}> classes that are loaded while a scenario runs, before and after it began */
    public static function provideClasses(): iterable
    {
        foreach (['Php\PhpCheck', 'Php\Run\Interpreter', 'Php\Run\Lambda', 'Php\Run\World\Catalog', 'Php\Run\World\Grouping', 'Php\Run\World\ScenarioReport'] as $class) {
            yield $class => ["TlaPhp\\{$class}"];
        }
    }

    #[DataProvider('provideClasses')]
    public function testACheckMayRunInTheAutoloaderInTheMiddleOfAnother(string $class): void
    {
        [$outer, $inner] = self::runProgram('inside', $class);
        self::assertSame(self::runProgram('one-after-the-other'), [$outer, $inner]);
        self::assertStringContainsString("concat('a', 'b')", $outer);
        self::assertStringContainsString("||('a', 'b')", $inner);
    }

    /** Errors in the code of the program go where they always go, with the settings that it has. */
    public function testErrorsOfTheProgramAreItsOwn(): void
    {
        [$text, $seen] = self::runProgram('noisy');
        self::assertStringStartsWith('Invariant violated: Voucher::isUsedOnce()', $text);
        $level = E_ALL & ~E_USER_NOTICE;
        self::assertSame([['a warning', $level, 'Asia/Tokyo'], ['a silent warning', $level & 4437, 'Asia/Tokyo'], ['a notice', $level, 'Asia/Tokyo']], $seen);
        // And without a handler PHP says nothing of what the program does not want to hear.
        self::assertSame([$text, []], self::runProgram('noisy', 'silent'));
    }

    public function testWorkersDoNotEndTheProgramTheyComeFrom(): void
    {
        [$withWorkers, $alone] = self::runProgram('workers', rest: "end\n");
        self::assertSame($alone, $withWorkers);
        // Where they cannot stop at once there are none, as they would do what the program does at its end.
        self::assertSame([$withWorkers, $alone], self::runProgram('workers', rest: "end\n", disabled: 'posix_kill'));
    }

    /** A check that never ends is stopped by what it calls, which runs with the settings of the program. */
    public function testTheProgramGetsItsSettingsBackWhenItStopsACheck(): void
    {
        $limit = ini_get('memory_limit');
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
        ini_set('precision', '5');
        $handler = static fn () => true;
        set_error_handler($handler);
        $said = $seen = null;
        try {
            Tla::checkPhp(self::GROWING, onProgress: static function (string $line) use (&$said, &$seen): never {
                $said = $line;
                $seen = [date_default_timezone_get(), ini_get('precision')];
                // Another one in the middle of it.
                self::assertTrue(Tla::checkPhp(__DIR__ . '/../fixtures/php/FixedAccount.php')->isSuccess());
                throw new \DomainException('enough');
            });
            self::fail('It does not end');
        } catch (\DomainException $error) {
            self::assertSame('enough', $error->getMessage());
        } finally {
            $now = [date_default_timezone_get(), ini_get('precision')];
            self::assertSame($handler, set_error_handler(null));
            restore_error_handler();
            restore_error_handler();
            ini_restore('precision');
            date_default_timezone_set($zone);
        }
        self::assertStringContainsString('the states may never end', (string) $said);
        self::assertSame(['Asia/Tokyo', '5'], $seen);
        self::assertSame(['Asia/Tokyo', '5'], $now);
        self::assertSame($limit, ini_get('memory_limit'));
    }

    /** Everything is as at the start of PHP during a check, and as the program had it after it, also when the check throws. */
    public function testPutsBackWhatItChanges(): void
    {
        $look = static function (): array {
            $state = [];
            foreach (Host::STATE as $class => $names) {
                foreach ($names as $name) {
                    $state["{$class}::{$name}"] = (new \ReflectionProperty($class, $name))->getValue();
                }
            }
            return [error_reporting(), date_default_timezone_get(), setlocale(LC_CTYPE, '0'), ini_get('bcmath.scale'), $state];
        };
        [$level, $zone, $locale, $scale, $state] = $first = $look();
        $defaults = [];
        foreach (Host::STATE as $class => $names) {
            foreach ($names as $name) {
                $property = new \ReflectionProperty($class, $name);
                $defaults["{$class}::{$name}"] = $property->getDefaultValue();
                $property->setValue(null, match (true) {
                    is_bool($property->getDefaultValue()) => !$property->getDefaultValue(),
                    is_int($property->getDefaultValue()) || (string) $property->getType() === '?int' => 7,
                    is_float($property->getDefaultValue()) => 7.5,
                    default => [],
                });
            }
        }
        error_reporting(E_ERROR);
        date_default_timezone_set('Asia/Tokyo');
        setlocale(LC_CTYPE, 'C');
        ini_set('bcmath.scale', '3');
        $during = null;
        $before = $look();
        try {
            Host::run('1G', null, static function () use ($look, &$during): never {
                $during = $look();
                throw new \DomainException();
            });
        } catch (\DomainException) {
        } finally {
            $after = $look();
            error_reporting($level);
            date_default_timezone_set($zone);
            setlocale(LC_CTYPE, (string) $locale);
            ini_set('bcmath.scale', (string) $scale);
            foreach ($state as $property => $value) {
                (new \ReflectionProperty(...explode('::', $property)))->setValue(null, $value);
            }
        }
        self::assertSame($first, $look());
        self::assertSame($before, $after);
        self::assertSame([E_ALL, get_cfg_var('date.timezone') ?: 'UTC', '0', $defaults], [$during[0], $during[1], $during[3], $during[4]]);
        self::assertNotSame($before[4], $during[4]);
    }

    public function testUsesTheMemoryItIsTold(): void
    {
        $limit = ini_get('memory_limit');
        foreach ([[new PhpOptions(), '4G'], [new PhpOptions(memory: '3G'), '3G'], [new PhpOptions(memory: null), $limit]] as [$options, $expected]) {
            $seen = null;
            Host::run($options->memory, null, static function () use (&$seen): void {
                $seen = ini_get('memory_limit');
            });
            self::assertSame($expected, $seen);
            self::assertSame($limit, ini_get('memory_limit'));
        }
    }

    /** A new static property has to be thought about: in KEPT when it is the same for every check, in Host::STATE when it is not. */
    public function testKnowsEveryStaticProperty(): void
    {
        $source = (string) realpath(__DIR__ . '/../../src');
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && preg_match_all('/^\s*(?:(?:public|protected|private)(?:\(set\))? )+static (?:[^\s$(]+ )?\$(\w+)/m', (string) file_get_contents($file->getPathname()), $matches) > 0) {
                $class = str_replace('/', '\\', substr($file->getPathname(), strlen($source) + 1, -4));
                array_push($found, ...array_map(static fn (string $name) => "{$class}::{$name}", $matches[1]));
            }
        }
        $state = [];
        foreach (Host::STATE as $class => $names) {
            array_push($state, ...array_map(static fn (string $name) => substr($class, strlen('TlaPhp\\')) . "::{$name}", $names));
        }
        self::assertEqualsCanonicalizing($found, [...self::KEPT, ...$state]);
    }
}
