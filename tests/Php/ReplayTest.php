<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\World\Replay;

/** A process that is run again from its log, when a cache of the system has more in it than the first time. */
final class ReplayTest extends TestCase
{
    /** @param list<list<mixed>> $log @return list<mixed> what each operation is answered */
    private static function ask(array $log, ?int $now, string ...$operations): array
    {
        $replay = new Replay($log, $now);
        $interpreter = new Interpreter(new Program(__FILE__), $replay);
        return array_map(static fn (string $operation) => $replay->call($operation, [], $interpreter), array_values($operations));
    }

    public function testReadsPastTheClockThatIsNotAskedAnyMore(): void
    {
        self::assertSame([['a row']], self::ask([['ok', 100, 'now'], ['ok', ['a row']]], 100, 'query'));
    }

    public function testKnowsTheTimeWhereItWasNotAskedBefore(): void
    {
        self::assertSame([100, ['a row'], 100], self::ask([['ok', ['a row']]], 100, 'now', 'query', 'now'));
        self::assertSame([100, ['a row']], self::ask([['ok', ['a row']], ['ok', 100, 'now']], null, 'now', 'query'));
    }

    public function testDoesNotGuessATimeThatHasChanged(): void
    {
        $this->expectException(PhpSourceError::class);
        self::ask([['ok', ['a row']], ['ok', 160, 'now']], 220, 'now');
    }
}
