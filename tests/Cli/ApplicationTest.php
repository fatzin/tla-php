<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Cli;

use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;

final class ApplicationTest extends TestCase
{
    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private static function runCommand(array $arguments): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertNotFalse($stdout);
        self::assertNotFalse($stderr);
        $exitCode = (new Application($stdout, $stderr))->run($arguments);
        rewind($stdout);
        rewind($stderr);
        return [$exitCode, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
    }

    public function testPrintsTheSyntaxTree(): void
    {
        [$exitCode, $output] = self::runCommand(['parse', __DIR__ . '/../fixtures/Counter.tla']);
        self::assertSame(0, $exitCode);
        self::assertStringStartsWith('(module Counter (extends Naturals)', $output);
    }

    public function testExitsWith150OnASyntaxError(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tla') . '.tla';
        file_put_contents($file, "---- MODULE Bad ----\nx == \n====");
        [$exitCode, , $error] = self::runCommand(['parse', $file]);
        unlink($file);
        self::assertSame(150, $exitCode);
        self::assertStringContainsString('Expected an expression', $error);
    }

    public function testExitsWith151OnABadConfig(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tla') . '.cfg';
        file_put_contents($file, 'CHECK_DEADLOCK maybe');
        [$exitCode] = self::runCommand(['parse', $file]);
        unlink($file);
        self::assertSame(151, $exitCode);
    }

    public function testExitsWith1OnAnUnknownCommand(): void
    {
        [$exitCode, , $error] = self::runCommand(['frobnicate']);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unknown command', $error);
    }

    public function testEvaluatesAConstantExpression(): void
    {
        [$exitCode, $output] = self::runCommand(['eval', '{x * x : x \\in 1..3}']);
        self::assertSame(0, $exitCode);
        self::assertSame("{1, 4, 9}\n", $output);
    }

    public function testEvaluatesInAModuleScope(): void
    {
        [$exitCode, $output] = self::runCommand(['eval', __DIR__ . '/../fixtures/eval/Main.tla', 'Quad(N)']);
        self::assertSame(0, $exitCode);
        self::assertSame("12\n", $output);
    }

    public function testExitsWith75OnAnEvaluationError(): void
    {
        [$exitCode, , $error] = self::runCommand(['eval', '1 = "a"']);
        self::assertSame(75, $exitCode);
        self::assertStringContainsString('Attempted to check equality', $error);
    }

    public function testExitsWith14OnAFailedAssert(): void
    {
        [$exitCode] = self::runCommand(['eval', 'Assert(FALSE, "no")']);
        self::assertSame(14, $exitCode);
    }

    public function testCheckExitsWithTlcCodes(): void
    {
        $fixtures = __DIR__ . '/../fixtures';
        [$exitCode, $output] = self::runCommand(['check', "{$fixtures}/Counter.tla"]);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('checking Counter', $output);
        self::assertStringContainsString('6 states generated, 5 distinct states found', $output);
        [$exitCode] = self::runCommand(['check', "{$fixtures}/check/DieHard.tla", '-config', "{$fixtures}/check/DieHard.cfg"]);
        self::assertSame(12, $exitCode);
        [$exitCode] = self::runCommand(['check', "{$fixtures}/check/Features.tla"]);
        self::assertSame(11, $exitCode);
        [$exitCode] = self::runCommand(['check', "{$fixtures}/check/Features.tla", '-deadlock', '-workers', '4']);
        self::assertSame(0, $exitCode);
        [$exitCode, , $error] = self::runCommand(['check', "{$fixtures}/check/Features.tla", '-memory']);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('-memory needs a size', $error);
    }

    public function testProvesTheTheoremsOfAModule(): void
    {
        [$exitCode, $output] = self::runCommand(['prove', __DIR__ . '/../fixtures/proofs/Peterson.tla', '--nofp']);
        self::assertStringContainsString('13 obligations: 13 proved.', $output);
        self::assertSame(0, $exitCode);
    }

    public function testExitsWith3WhenSomethingIsNotProved(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tla') . '.tla';
        file_put_contents($file, "---- MODULE Bad ----\nEXTENDS Integers\nTHEOREM Good == 1 + 1 = 2 OBVIOUS\nTHEOREM Wrong == \\A n \\in Int : n > 0 OBVIOUS\n====");
        [$exitCode, $output] = self::runCommand(['prove', $file, '--nofp']);
        [$other] = self::runCommand(['prove', $file, '--nofp', '--theorem=Good']);
        unlink($file);
        self::assertSame(3, $exitCode);
        self::assertStringContainsString("Bad.tla:4:1: Wrong: not proved\n", str_replace(basename($file), 'Bad.tla', $output));
        self::assertSame(0, $other);
    }

    public function testChoosesWhatToProve(): void
    {
        $file = __DIR__ . '/../fixtures/proofs/Peterson.tla';
        [$exitCode, $output] = self::runCommand(['prove', $file, '--summary']);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString("Safety: 9 to prove\nSum: 4 to prove\n2 theorems, 13 obligations: 13 to prove. Nothing was proved.\n", $output);
        // The line inside a step gives the step.
        [, $output] = self::runCommand(['prove', $file, '--nofp', '--verbose', '--line=57']);
        self::assertStringContainsString('Peterson.tla:56:1: Sum <1>4: proved', $output);
        self::assertStringContainsString("\n1 obligations: 1 proved.", $output);
        [$exitCode, $output] = self::runCommand(['prove', $file, '--method=temporal']);
        self::assertSame(3, $exitCode);
        self::assertStringContainsString('12 not proved', $output);
    }

    public function testRemembersWhatWasProvedAndNothingElse(): void
    {
        $directory = self::makeDirectory();
        try {
            $file = "{$directory}/Cached.tla";
            $source = "---- MODULE Cached ----\nEXTENDS Integers\nCONSTANT a\nD == 1\nTHEOREM One == a = 1 => a = D BY DEF D\nTHEOREM Wrong == a = 1 OBVIOUS\n====";
            $prove = static function (string $source, string ...$options) use ($file): string {
                file_put_contents($file, $source);
                return self::runCommand(['prove', $file, ...$options])[1];
            };
            self::assertStringContainsString("2 obligations: 1 proved, 1 not proved. Fin", $prove($source));
            self::assertFileExists("{$directory}/.tlacache/Cached.proved");
            self::assertStringContainsString("2 obligations: 1 proved, 1 not proved (1 by an earlier run)", $prove($source));
            self::assertStringContainsString("2 obligations: 1 proved, 1 not proved. Fin", $prove($source, '--nofp'));
            // Another place is the same obligation; another definition, fact or goal is not.
            self::assertStringContainsString('(1 by an earlier run)', $prove(str_replace('CONSTANT a', "\n\nCONSTANT b, a", $source)));
            self::assertStringContainsString('2 obligations: 2 not proved. Fin', $prove(str_replace('D == 1', 'D == 2', $source)));
            self::assertStringContainsString('2 obligations: 2 not proved. Fin', $prove(str_replace(' BY DEF D', ' OBVIOUS', $source)));
            self::assertStringContainsString('2 obligations: 2 not proved. Fin', $prove(str_replace('a = 1 => a = D', 'a = 1 => a = D + 1', $source)));
            self::assertStringContainsString('2 obligations: 1 proved, 1 not proved. Fin', $prove($source, '--cleanfp'));
            // A line that is not whole says nothing, and does not spoil the next.
            $cache = "{$directory}/.tlacache/Cached.proved";
            file_put_contents($cache, substr((string) file_get_contents($cache), 0, -10));
            self::assertStringContainsString('2 obligations: 1 proved, 1 not proved. Fin', $prove($source));
            self::assertStringContainsString('(1 by an earlier run)', $prove($source));
        } finally {
            self::removeDirectory($directory);
        }
    }

    /** With scripts for a solver: none is installed with the tests. */
    public function testAsksAnExternalSolverOnlyWhenToldTo(): void
    {
        $directory = self::makeDirectory();
        try {
            $file = "{$directory}/Solved.tla";
            file_put_contents($file, "---- MODULE Solved ----\nEXTENDS Integers\nCONSTANTS a, P(_), S\nTHEOREM Easy == 1 + 1 = 2 OBVIOUS\nTHEOREM Hard == P(a + 1) /\\ {x \\in S : P(x)} = {} OBVIOUS\n====");
            $solver = static function (string $script) use ($directory): string {
                file_put_contents("{$directory}/solver.sh", "#!/bin/sh\n{$script}\n");
                return "--solver=sh {$directory}/solver.sh";
            };
            $unsat = $solver("cp \"\$1\" {$directory}/seen.smt2; echo unsat");
            [$exitCode, $output] = self::runCommand(['prove', $file, '--verbose', $unsat]);
            self::assertSame(0, $exitCode);
            self::assertStringContainsString('Hard: proved by the external solver', $output);
            self::assertStringContainsString('2 obligations: 1 proved, 1 proved by the external solver. Fin', $output);
            $seen = (string) file_get_contents("{$directory}/seen.smt2");
            self::assertStringEndsWith("(check-sat)\n", $seen);
            self::assertSame(substr_count($seen, '('), substr_count($seen, ')'));
            // Its proofs are remembered for it, not for us.
            self::assertStringContainsString('2 obligations: 1 proved, 1 not proved (1 by an earlier run)', self::runCommand(['prove', $file])[1]);
            self::assertStringContainsString('1 proved by the external solver (2 by an earlier run)', self::runCommand(['prove', $file, $unsat])[1]);
            foreach (['echo sat', 'echo unknown', 'echo "(error \"line 3\")"; echo unsat', 'exit 1', ''] as $script) {
                self::assertStringContainsString('2 obligations: 1 proved, 1 not proved.', self::runCommand(['prove', $file, '--nofp', $solver($script)])[1], $script);
            }
            self::assertStringContainsString('1 not proved in time', self::runCommand(['prove', $file, '--nofp', '--timeout=0.3', $solver('exec sleep 20')])[1]);
        } finally {
            self::removeDirectory($directory);
        }
    }

    private static function makeDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir($directory);
        return $directory;
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $path => $file) {
            $file->isDir() ? rmdir($path) : unlink($path);
        }
        rmdir($directory);
    }

    public function testRefusesBadArgumentsOfProve(): void
    {
        self::assertSame(1, self::runCommand(['prove'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', 'b.tla'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', '--timeout=never'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', '--workers=0'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', '--line=x'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', '--stretch=0'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', '--method=z3'])[0]);
        self::assertSame(1, self::runCommand(['prove', 'a.tla', '--solver='])[0]);
    }

    /** Composer loads files of all packages of a project before the command begins: what PHP says of them is not in its answer. */
    public function testNoticesOfOtherPackagesAreNotInTheAnswer(): void
    {
        $home = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        mkdir("{$home}/vendor/tla-php/tla/bin", 0777, true);
        $root = dirname(__DIR__, 2);
        copy("{$root}/bin/tla", "{$home}/vendor/tla-php/tla/bin/tla");
        file_put_contents("{$home}/vendor/autoload.php", '<?php function old(string $a = null) {} trigger_error("old", E_USER_DEPRECATED); require ' . var_export("{$root}/vendor/autoload.php", true) . ';');
        file_put_contents("{$home}/composer.json", '{}');
        exec('cd ' . escapeshellarg($home) . ' && ' . escapeshellarg(PHP_BINARY) . " -d display_errors=1 -d error_reporting=-1 vendor/tla-php/tla/bin/tla eval '1 + 1' 2>&1", $lines, $code);
        unlink("{$home}/composer.json");
        unlink("{$home}/vendor/autoload.php");
        unlink("{$home}/vendor/tla-php/tla/bin/tla");
        foreach (['vendor/tla-php/tla/bin', 'vendor/tla-php/tla', 'vendor/tla-php', 'vendor', ''] as $directory) {
            rmdir("{$home}/{$directory}");
        }
        self::assertSame([['2'], 0], [$lines, $code]);
    }
}
