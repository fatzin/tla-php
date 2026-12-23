<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AsksPages.php';

/**
 * A process goes on from a copy of one whose application has started. Nothing that it does may show that, nor reach
 * another process. Each case leaves something in boot(), changes it, and stops at an operation, so that it is run again
 * for each answer.
 */
final class SnapshotTest extends TestCase
{
    use AsksPages;

    private const string APP = __DIR__ . '/../fixtures/apps/plain-shop';

    /** @return iterable<string, array{string, string, string}> what boot() does, what gives a text of it, and that text */
    public static function provideCases(): iterable
    {
        yield 'a static property and what it refers to' => [
            'Kept::$items = [new ArrayObject([1])]; Kept::$other = Kept::$items[0];',
            'Kept::$items[0][] = 2; return count(Kept::$other) . (Kept::$items[0] === Kept::$other ? " same" : " not the same");',
            '2 same',
        ];
        yield 'a static variable of a function' => ['count_up(); count_up();', 'return (string) count_up();', '3'];
        yield 'a static variable of a closure' => [
            'Kept::$other = function () { static $n = 10; return ++$n; }; (Kept::$other)();',
            '$copy = clone Kept::$other; return (Kept::$other)() . " " . (Kept::$other)() . " " . $copy();',
            '12 13 12',
        ];
        yield 'what a closure holds by reference' => [
            '$n = 1; Kept::$items = ["add" => function () use (&$n) { $n++; }, "get" => function () use (&$n) { return $n; }];',
            '(Kept::$items["add"])(); return (string) (Kept::$items["get"])();',
            '2',
        ];
        yield 'the object of a closure' => [
            'Kept::$other = new Counter(); Kept::$items = [Kept::$other->up(...), fn () => Kept::$other->n];',
            '(Kept::$items[0])(); return Kept::$other->n . " " . (Kept::$items[1])();',
            '1 1',
        ];
        yield '__invoke of a closure' => [
            '$n = 5; $add = function (int $by) use (&$n) { return $n += $by; }; Kept::$items = [$add, $add->__invoke(...)];',
            'return (Kept::$items[0])(1) . " " . (Kept::$items[1])(1);',
            '6 7',
        ];
        yield 'an array item that is a reference' => [
            '$n = 1; Kept::$items = [&$n, &$n];',
            '$items = &Kept::$items; $items[0] = 7; return (string) Kept::$items[1];',
            '7',
        ];
        yield 'a WeakMap and a WeakReference' => [
            '$key = new Counter(); Kept::$items = [$key, new WeakMap(), WeakReference::create($key)]; Kept::$items[1][$key] = "kept"; unset($key);',
            '$of = Kept::$items[1][Kept::$items[0]]; $is = Kept::$items[2]->get() === Kept::$items[0]; $before = count(Kept::$items[1]); Kept::$items[0] = null; return "$of " . ($is ? "same" : "other") . " $before " . count(Kept::$items[1]) . " " . gettype(Kept::$items[2]->get());',
            'kept same 1 0 NULL',
        ];
        yield 'a WeakMap that keeps itself alive' => [
            '$map = new WeakMap(); $key = new Counter(); $map[$key] = [$map, $key]; Kept::$other = $key; Kept::$items = [$map];',
            'return (Kept::$items[0][Kept::$other][0] === Kept::$items[0] ? "same" : "other") . (Kept::$items[0][Kept::$other][1] === Kept::$other ? " same" : " other");',
            'same same',
        ];
        yield 'a stream in memory, and where it is' => [
            'Kept::$other = fopen("php://memory", "w+"); fwrite(Kept::$other, "one two"); fseek(Kept::$other, 4);',
            '$read = fread(Kept::$other, 10); fwrite(Kept::$other, "!"); rewind(Kept::$other); return $read . " " . stream_get_contents(Kept::$other);',
            'two one two!',
        ];
        if (PHP_VERSION_ID >= 80400) {
            yield 'a number of BcMath' => [
                'Kept::$other = new BcMath\Number("0.10"); Kept::$items = [Kept::$other, new BcMath\Number("1.0")];',
                '$same = Kept::$items[0] === Kept::$other ? "same" : "other"; Kept::$other += 1; Kept::$items[1] /= 3; return $same . " " . Kept::$other . " " . implode(" ", Kept::$items);',
                'same 1.10 0.10 0.33333333333',
            ];
        }
        yield 'an iterator in the middle' => [
            'Kept::$other = new ArrayIterator([1, 2, 3]); Kept::$other->next(); Kept::$items = [1, 2, 3]; next(Kept::$items);',
            '$at = Kept::$other->current() . current(Kept::$items); Kept::$other->next(); return $at . Kept::$other->current();',
            '223',
        ];
        yield 'handlers, settings and loaders' => [
            'set_error_handler(function ($level, $text) { Kept::$items[] = $text; return true; }); date_default_timezone_set("Asia/Tokyo"); spl_autoload_register(function ($class) { Kept::$items[] = $class; });',
            'trigger_error("told"); class_exists("NotThere"); restore_error_handler(); return implode(",", Kept::$items) . " " . date_default_timezone_get();',
            'told,NotThere Asia/Tokyo',
        ];
        yield 'constants and the environment' => [
            'define("STARTED", ["yes"]); putenv("STARTED_AT=here"); $_SERVER["STARTED"] = 1;',
            'return STARTED[0] . getenv("STARTED_AT") . $_SERVER["STARTED"];',
            'yeshere1',
        ];
        yield 'a finished generator' => [
            '$run = (function () { yield 1; return 2; })(); foreach ($run as $_); Kept::$other = $run;',
            'return (string) Kept::$other->getReturn();',
            '2',
        ];
        yield 'a generator in the middle, which cannot be copied' => [
            'Kept::$other = (function () { yield 1; yield 2; yield 3; })(); Kept::$other->next();',
            '$at = Kept::$other->current(); Kept::$other->next(); return $at . Kept::$other->current();',
            '23',
        ];
        yield 'an enum, and an object that only refers to itself' => [
            'Kept::$items = [Size::Big]; $loop = new Counter(); $loop->self = $loop; Kept::$other = $loop;',
            'return (Kept::$items[0] === Size::Big ? "same" : "other") . (Kept::$other->self->self === Kept::$other ? " same" : " other");',
            'same same',
        ];
        yield 'a lazy object' => [
            'Kept::$other = (new ReflectionClass(Counter::class))->newLazyGhost(function (Counter $made) { $made->n = 40; });',
            '$was = (new ReflectionClass(Counter::class))->isUninitializedLazyObject(Kept::$other) ? "lazy " : "ready "; Kept::$other->up(); return $was . Kept::$other->n;',
            'lazy 41',
        ];
        yield 'random numbers' => [
            'Kept::$other = bin2hex(random_bytes(4));',
            'return Kept::$other === bin2hex(random_bytes(4)) ? "the same again" : "new ones";',
            'new ones',
        ];
        yield 'the time' => [
            'Kept::$other = time();',
            'return time() - Kept::$other < 100_000 ? "soon" : "late";',
            'soon',
        ];
    }

    #[DataProvider('provideCases')]
    public function testIsAsIfTheApplicationHadStarted(string $boot, string $use, string $expected): void
    {
        $text = $this->runScenario(self::APP, self::write($boot, $use, "\$said === '{$expected}'"));
        self::assertStringNotContainsString('wrong', $text);
        self::assertStringContainsString('14 distinct states, 14 steps tried', $text);
    }

    /** At the end of a process, objects are destroyed in the order they were made, also those that only refer to themselves. */
    public function testDestroysInOrder(): void
    {
        $text = $this->runScenario(self::APP, <<<'PHP'
            final class Kept { public static array $items = []; public static string $who = ''; }
            final class Dies
            {
                public ?object $self = null;
                public function __construct(private int $number) {}
                public function __destruct()
                {
                    // The application also starts to ask isInOrder(), which can change nothing.
                    Kept::$who === '' || (new mysqli('db', 'shop', 'shop', 'shop'))->query("INSERT INTO coupons (code, amount) VALUES ('" . Kept::$who . "', {$this->number})");
                }
            }
            #[Scenario] final class LastWords
            {
                public function setUp(): void { Model::schema(str_replace('code VARCHAR(20) NOT NULL UNIQUE', 'code VARCHAR(20) NOT NULL', file_get_contents('schema.sql'))); }
                public function boot(): void
                {
                    Kept::$items = ['b' => new Dies(1), 'a' => new Dies(2)];
                    $loop = new Dies(3);
                    $loop->self = $loop;
                }
                #[Process] public function one(): void { Kept::$who = 'one'; }
                #[Process] public function two(): void { Kept::$who = 'two'; }
                #[AtEnd] public function isInOrder(): bool
                {
                    foreach (['one', 'two'] as $who) {
                        $numbers = array_values(array_map(fn (array $row) => (int) $row['amount'], array_filter(Model::rows('coupons'), fn (array $row) => $row['code'] === $who)));
                        if ($numbers !== [1, 2, 3]) {
                            throw new LogicException("wrong: {$who} " . implode(' ', $numbers));
                        }
                    }
                    return true;
                }
            }
            PHP);
        self::assertStringNotContainsString('wrong', $text);
        self::assertStringContainsString('No error found', $text);
    }

    private static function write(string $boot, string $use, string $isRight): string
    {
        return <<<PHP
            final class Kept { public static array \$items = []; public static mixed \$other = null; }
            final class Counter { public int \$n = 0; public ?object \$self = null; public function up(): void { \$this->n++; } }
            enum Size { case Big; case Small; }
            function count_up(): int { static \$n = 0; return ++\$n; }
            function use_it(): string { {$use} }
            #[Scenario] final class FromACopy
            {
                public function setUp(): void { Model::schema('schema.sql'); }
                public function boot(): void { {$boot} }
                #[Process] public function one(): void { \$this->go('one'); }
                #[Process] public function two(): void { \$this->go('two'); }
                private function go(string \$name): void
                {
                    \$said = use_it();
                    {$isRight} ?: throw new LogicException("wrong: \$said");
                    \$db = new mysqli('db', 'shop', 'shop', 'shop');
                    \$had = \$db->query('SELECT COUNT(*) FROM coupons')->fetch_row()[0];
                    \$db->query("INSERT INTO coupons (code, amount) VALUES ('\$name', \$had)");
                }
            }
            PHP;
    }
}
