<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Cli\Application;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\World\Replay;
use TlaPhp\Php\Run\World\Suspended;

/** PHP in WebAssembly has no fibers. A scenario has the same answer there, and what cannot do without them is refused. */
final class WithoutFibersTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    protected function tearDown(): void
    {
        putenv('TLA_PHP_NO_FIBERS');
    }

    /** @return array{int, string} */
    private static function check(string $file, bool $hasFibers): array
    {
        putenv('TLA_PHP_NO_FIBERS' . ($hasFibers ? '' : '=1'));
        [$out, $errors] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $exit = (new Application($out, $errors))->run(['php', $file]);
        return [$exit, stream_get_contents($out, offset: 0) . stream_get_contents($errors, offset: 0)];
    }

    #[DataProvider('files')]
    public function testSaysTheSameWithoutFibers(string $file, int $exit): void
    {
        $with = self::check(self::ROOT . "/{$file}", true);
        self::assertSame($exit, $with[0], $with[1]);
        self::assertSame($with, self::check(self::ROOT . "/{$file}", false));
    }

    /** @return iterable<string, array{string, int}> */
    public static function files(): iterable
    {
        foreach (glob(self::ROOT . '/site/playground/*.php') ?: [] as $file) {
            yield basename($file) => ['site/playground/' . basename($file), str_ends_with($file, 'Fixed.php') ? 0 : 12];
        }
        yield 'a transaction' => ['tests/fixtures/scenarios/plain/Transfer.php', 12];
        yield 'a crash' => ['tests/fixtures/scenarios/laravel/scenarios/ChargeScenario.php', 12];
        yield 'Doctrine' => ['tests/fixtures/scenarios/symfony/scenarios/WalletScenario.php', 12];
    }

    public function testRefusesAGenerator(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'tla-fibers-');
        file_put_contents($file, <<<'PHP'
            <?php
            final class Counter
            {
                private int $n = 0;
                private function all() { yield 1; yield 2; }
                public function go(): void { foreach ($this->all() as $n) { $this->n = $n; } }
                #[TlaPhp\Php\Attribute\Invariant]
                public function isSmall(): bool { return $this->n < 3; }
            }
            PHP);
        try {
            self::assertSame(0, self::check($file, true)[0]);
            [$exit, $text] = self::check($file, false);
        } finally {
            unlink($file);
        }
        self::assertSame(255, $exit, $text);
        self::assertStringContainsString('A generator needs fibers, which this PHP does not have', $text);
    }

    public function testAProcessStopsOnlyOnce(): void
    {
        $replay = new Replay([]);
        $interpreter = new Interpreter(new Program(__FILE__), $replay);
        foreach (['sql', 'commit'] as $operation) {
            try {
                $replay->call($operation, [], $interpreter);
                self::fail('It has no answer');
            } catch (Suspended $wait) {
                self::assertSame('sql', $wait->operation, 'what runs on the way out does not take its place');
            }
        }
        self::assertSame('sql', $replay->wait?->operation);
    }
}
