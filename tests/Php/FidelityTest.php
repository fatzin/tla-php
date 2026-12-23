<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Translator;

/** The generated specification does what the PHP does, checked by running the PHP of the fixtures. */
final class FidelityTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/php';

    /** @return iterable<string, array{string, int, int, int}> class, distinct states of the checker, calls and how many of them throw */
    public static function fixtures(): iterable
    {
        yield 'Account' => ['Account', 61, 610, 132];
        yield 'FixedAccount' => ['FixedAccount', 36, 360, 116];
        yield 'Order' => ['Order', 15, 135, 61];
        yield 'Inventory' => ['Inventory', 1178, 33670, 6602];
        yield 'JobQueue' => ['JobQueue', 2080, 29120, 8944];
        yield 'Arithmetic' => ['Arithmetic', 172, 2236, 172];
        yield 'Conditions' => ['Conditions', 48, 1584, 240];
        yield 'MixedTypes' => ['MixedTypes', 316, 2844, 0];
        // Its constraint stops the search: the checker also shows the states just outside.
        yield 'AuditLog' => ['AuditLog', 26, 78, 0];
    }

    /**
     * Every reachable object, every call: the same results, exceptions, new
     * values and predicates as the model; then the same states as the checker.
     */
    #[DataProvider('fixtures')]
    public function testTheModelDoesWhatTheObjectDoes(string $class, int $distinct, int $calls, int $throws): void
    {
        $explorer = $this->makeExplorer($class);
        $explorer->compare();
        self::assertSame([], array_slice($explorer->differences, 0, 10));
        self::assertSame([$distinct, $calls, $throws, 0, 0], [$explorer->result->distinct, $explorer->calls, $explorer->throws, $explorer->stops, $explorer->refusals]);
    }

    public function testTheModelStopsWherePhpWarns(): void
    {
        $explorer = $this->makeExplorer('Warnings');
        $explorer->compare(1000);
        self::assertSame([], array_slice($explorer->differences, 0, 10));
        self::assertGreaterThan(0, $explorer->stops);
        self::assertLessThan(1000, count($explorer->states), 'every state was explored');
    }

    private function makeExplorer(string $class): ObjectExplorer
    {
        foreach (glob(self::FIXTURES . '/*.php') ?: [] as $file) {
            require_once $file;
        }
        return new ObjectExplorer(Translator::translate(self::FIXTURES . "/{$class}.php"));
    }
}
