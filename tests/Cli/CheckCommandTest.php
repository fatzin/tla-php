<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;
use TlaPhp\Value\Values;

/** How `tla check` reads its options. What they do is in tests/Check. */
final class CheckCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tla-php-command-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents("{$this->directory}/Tick.tla", <<<'TLA'
            ---- MODULE Tick ----
            EXTENDS Naturals, TLC
            VARIABLE x
            Init == x = 0 /\ Print("starts", TRUE)
            Next == x' = (x + 1) % 4
            Low == x < 2
            Never == x > 7 /\ x' = 0
            ====
            TLA);
        file_put_contents("{$this->directory}/Tick.cfg", "INIT Init\nNEXT Next\n");
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path)) {
                array_map($remove, glob("{$path}/*") ?: []);
                rmdir($path);
            } else {
                unlink($path);
            }
        };
        $remove($this->directory);
        Values::$isTerse = false;
    }

    /** @return array{int, string, string} */
    private function runCheck(string ...$options): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);
        $exitCode = (new Application($stdout, $stderr))->run(['check', ...array_values($options), "{$this->directory}/Tick.tla"]);
        rewind($stdout);
        rewind($stderr);
        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    /** @param list<string> $options */
    #[DataProvider('accepted')]
    public function testAccepts(array $options): void
    {
        [$exitCode, $output, $error] = $this->runCheck(...$options);
        self::assertSame('', $error);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('5 states generated, 4 distinct states found', $output);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function accepted(): iterable
    {
        foreach ([
            '-cleanup', '-gzip', '-modelcheck', '-fp 3', '-fpbits 1', '-fpmem .5', '-noTE', '-noGenerateSpecTE', '-terse', '-nowarning', '-difftrace', '-view', '-tool',
            '--coverage 1', '-coverage 0', '-lncheck final', '-maxSetSize 100', '-checkpoint 5', '-checkpoint 0', '-inv x<9 -invlevel 9', '-metadir /tmp/none', '-generateSpecTE',
        ] as $options) {
            yield $options => [explode(' ', $options)];
        }
    }

    /** @param list<string> $options */
    #[DataProvider('refused')]
    public function testRefuses(array $options, string $message): void
    {
        [$exitCode, $output, $error] = $this->runCheck(...$options);
        self::assertSame(1, $exitCode);
        self::assertSame('', $output);
        self::assertStringContainsString($message, $error);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refused(): iterable
    {
        foreach ([
            '-wat' => 'Unknown option `-wat`.',
            '-lncheck x' => '-lncheck needs default, final or off.',
            '-dfid x' => '-dfid needs',
            '-dfid 3 -workers 2' => 'one worker only',
            '-dfid 3 -checkpoint 1' => 'has no checkpoints',
            '-simulate num=1 -dfid 3' => '-dfid does not work with -simulate',
            '-generate num=1 -checkpoint 3' => '-checkpoint does not work with -generate',
            '-dump f -recover x' => 'does not work with -recover',
            '-dump dot,foo f' => 'no option foo',
            '-dumpTrace xml f' => 'json and tla, not xml',
            '-postCondition Foo' => 'Module!Operator',
            '-loadTrace tlc f' => 'the format json',
            '-simulate num=1 -loadTrace json f' => '-loadTrace does not work with -simulate',
            '-coverage often' => '-coverage needs',
        ] as $options => $message) {
            yield $options => [explode(' ', $options), $message];
        }
    }

    public function testRefusesToRecoverWhatIsNotThere(): void
    {
        [$exitCode, , $error] = $this->runCheck('-recover', 'nowhere');
        self::assertNotSame(0, $exitCode);
        self::assertStringContainsString('There is no checkpoint in nowhere', $error);
    }

    public function testUserFileReceivesWhatTheSpecificationPrints(): void
    {
        [, $output] = $this->runCheck('-userFile', "{$this->directory}/printed.txt");
        self::assertStringNotContainsString('starts', $output);
        self::assertSame("\"starts\"  TRUE\n", file_get_contents("{$this->directory}/printed.txt"));
    }

    public function testToolSaysWhichFilesWereRead(): void
    {
        [, $output] = $this->runCheck('-tool', '-seed', '5');
        self::assertStringStartsWith('@!@!@STARTMSG 2262:0 @!@!@', $output);
        self::assertMatchesRegularExpression('/^Running breadth-first search Model-Checking with fp \d+ and seed 5 with 1 worker on /m', $output);
        self::assertStringContainsString("Semantic processing of module Tick\n", $output);
        self::assertStringContainsString("@!@!@STARTMSG 2193:0 @!@!@\n", $output);
    }
}
