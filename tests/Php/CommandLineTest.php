<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Plain;
use TlaPhp\Php\Run\Program;

/** A whole program run as the command line runs it, which is how the tests of php-src run too. */
final class CommandLineTest extends TestCase
{
    /** Programs with syntax that older versions of PHP do not have, or for what only newer ones say. */
    private const array NEEDS = ['addresses.php' => 80500, 'attributes-and-hooks.php' => 80500, 'comparisons-and-magic.php' => 80500, 'constant-expressions.php' => 80500, 'dates.php' => 80400, 'exit-and-dynamic-calls.php' => 80500, 'file-objects.php' => 80400, 'hooks-from-outside.php' => 80500, 'host-dates.php' => 80400, 'host-numbers.php' => 80400, 'host-shown.php' => 80500, 'host-texts.php' => 80500, 'inner-iterators.php' => 80500, 'lazy-hooks.php' => 80400, 'lazy-objects.php' => 80400, 'magic-property.php' => 80500, 'offsets.php' => 80500, 'operands.php' => 80500, 'order-of-parts.php' => 80500, 'places.php' => 80500, 'references.php' => 80500, 'request-body.php' => 80400, 'shadowed-properties.php' => 80400, 'ticks-in-order.php' => 80500, 'ticks-of-methods.php' => 80500, 'traces-of-files.php' => 80500, 'unpacking.php' => 80500];

    /** @return iterable<string, array{string}> */
    public static function providePrograms(): iterable
    {
        foreach (glob(__DIR__ . '/../fixtures/php-cli/*.php') ?: [] as $file) {
            yield basename($file) => [(string) realpath($file)];
        }
    }

    #[DataProvider('providePrograms')]
    public function testPrintsTheSame(string $file): void
    {
        if (basename($file) === 'documents.php' && LIBXML_VERSION < 21400) {
            self::markTestSkipped('An older libxml writes paths and characters in another way');
        }
        if (PHP_VERSION_ID < (self::NEEDS[basename($file)] ?? 0)) {
            self::markTestSkipped('This PHP cannot run it to compare');
        }
        $expected = self::runWithPhp($file);
        $printed = $this->run_($file);
        self::assertSame(self::simplify($expected), self::simplify($printed));
    }

    /** Leaves out what PHP 8.6 says and the interpreter does not. */
    private static function simplify(string $text): string
    {
        if (PHP_VERSION_ID < 80600) {
            return $text;
        }
        // It makes one object for all uses of some closures, so that others have lower numbers.
        // Its messages name the place of a class without a name.
        return (string) preg_replace(['/(?<=\))#\d+/', '/(?<=@anonymous)\0[^\0]*?:\d+\$[0-9a-f]+/'], ['#N', ''], $text);
    }

    private static function runWithPhp(string $file): string
    {
        $settings = ['zend.assertions=1', 'zend.exception_ignore_args=0', 'display_errors=1', 'log_errors=0', 'html_errors=0', 'error_reporting=32767', 'opcache.enable_cli=0', 'fatal_error_backtraces=1', 'zend.exception_string_param_max_len=15'];
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d ' . implode(' -d ', $settings) . ' ' . escapeshellarg($file) . ' 2>&1');
    }

    /** @return iterable<string, array{string}> declarations that PHP refuses, or only complains about */
    public static function provideClasses(): iterable
    {
        yield 'redeclared' => ['class A {} if (true) { class A {} }'];
        yield 'a trait that is a class' => ['class A {} class B { use A; }'];
        yield 'an interface that is a class' => ['class A {} class B implements A {}'];
        yield 'a parent that is a trait' => ['trait A {} if (true) { class B extends A {} }'];
        yield 'a final parent' => ['final class A {} class B extends A {}'];
        yield 'a parent that comes later' => ['class C extends B {} class B extends A {} class A {} echo "end";'];
        yield 'a parent that needs an interface' => ['var_dump(class_exists("B")); class B extends A {} class A implements Countable { function count(): int { return 1; } } var_dump(class_exists("B"));'];
        yield 'a final method' => ['interface I {} class A implements I { final function f() {} } class B extends A { function f() {} }'];
        yield 'static or not' => ['interface I {} class A implements I { static function f() {} } class B extends A { function f() {} }'];
        yield 'visibility' => ['interface I {} class A implements I { protected function f() {} } class B extends A { private function f() {} }'];
        yield 'a parameter' => ['interface I { function f(int $a, ?string &$b = null, self|array ...$c): static; } class A implements I { function f(string $a, ?string &$b = null, self|array ...$c): static { return $this; } }'];
        yield 'defaults' => ['interface I { const X = 1; function f($a = [1], $b = self::X, $c = "a long text here", $d = 1 + 2, $e = -1.5, $f = []); } class A implements I { function f() {} }'];
        yield 'a wider return type' => ['interface I { function f(): iterable; } class A implements I { function f(): iterable|int { return 1; } }'];
        yield 'a narrower return type' => ['class X implements IteratorAggregate { function getIterator(): Generator { yield 1; } } interface I { function f(): iterable; } class A implements I { function f(): X { return new X; } } foreach ((new A)->f() as $x) { echo $x; }'];
        yield 'a type of a class that is not there' => ['interface I { function f(): X; } class A implements I { function f(): Y { } }'];
        yield 'classes that need each other' => ['interface I { function f(): I; } class A implements I { function f(): B { return new B; } } class B extends A { function f(): C { return new C; } } class C extends B {} var_dump((new A)->f()->f());'];
        yield 'an intersection' => ['interface X {} interface Y {} class Z implements X, Y {} interface I { function f(): X&Y; } class A implements I { function f(): Z { return new Z; } } class B implements I { function f(): X { return new Z; } }'];
        yield 'a tentative type' => ['class A implements Countable { function count() { return 1; } } echo count(new A);'];
        yield 'a tentative type that is not said' => ['class A implements Countable { #[ReturnTypeWillChange] function count() { return 1; } } echo count(new A);'];
        yield 'abstract methods' => ['interface I { function a(); function b(); function c(); function d(); } class A implements I { function b() {} } '];
        yield 'one abstract method, without a name' => ['interface I { function a(); } new class implements I {};'];
        yield 'a final parent, without a name' => ['final class A {} new class extends A {};'];
        yield 'a parameter, without a name' => ['class A { function f(int $a) {} } new class extends A { function f(string $a) {} };'];
        yield 'an override, without a name' => ['new class { #[Override] function f() {} };'];
        yield 'a static method of a trait' => ['class P { function f() {} } trait T { static function f() {} } class A extends P { use T; }'];
        yield 'a trait against an interface' => ['interface P { function f(array $a); } trait T { function f(P $a) {} } class A implements P { use T; }'];
        yield 'an ambiguous constant' => ['interface I { const X = 1; } interface J { const X = 1; } class A implements I, J {}'];
        yield 'a final constant' => ['interface I { final const X = 1; } class A implements I { const X = 2; }'];
        yield 'the type of a property' => ['interface I {} class A implements I { public ?int $a; } class B extends A { public int $a; }'];
        yield 'the visibility of a property' => ['interface I {} class A implements I { public $a; } class B extends A { protected $a; }'];
        yield 'methods of two traits' => ['trait T { function f() {} } trait U { function f() {} } class A { use T, U; }'];
        yield 'methods of two traits, one left out' => ['trait T { function f() { echo 1; } } trait U { function f() { echo 2; } } class A { use T, U { T::f insteadof U; U::f as protected g; f as final; } }'];
        yield 'a rule without a method' => ['trait T {} class A { use T { f as g; } }'];
        yield 'properties of traits' => ['trait T { public $a = 1; } class A { use T; public $a = 2; }'];
        yield 'constants of traits' => ['trait T { const X = 1; } class A { use T; const X = 2; }'];
        yield 'an abstract method of a trait' => ['trait T { abstract function f(int $a); } class A { use T; function f(string $a) {} }'];
        yield 'a trait against the parent' => ['class P { function f(array $a) {} } trait T { function f(P $a) {} } class A extends P { use T; }'];
        yield 'Traversable' => ['class A implements Traversable {}'];
        yield 'Throwable' => ['class A implements Throwable {}'];
        yield 'an override' => ['interface I { function f(); } class A implements I { #[Override] function f() {} #[Override] function g() {} }'];
        yield 'an alias with a reserved name' => ['class A {} class_alias("A", "B"); var_dump(new B); class_alias("A", "x\\\\int");'];
        yield 'a function twice' => ['if (true) { function f() { echo 1; } } f(); if (true) { function f() { echo 2; } }'];
        yield 'an autoloader that throws' => ['spl_autoload_register(function ($n) { echo "[$n]"; throw new Exception("no $n"); }); try { class A extends Nope {} } catch (Exception $e) { echo $e->getMessage(); } var_dump(class_exists("A", false));'];
    }

    #[DataProvider('provideClasses')]
    public function testDeclaresClassesAsPhpDoes(string $code): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tla-php-class-');
        self::assertIsString($file);
        try {
            file_put_contents($file, "<?php\n" . str_replace(' class ', "\nclass ", $code));
            self::assertSame(self::simplify(self::runWithPhp($file)), self::simplify($this->run_($file)));
        } finally {
            unlink($file);
        }
    }

    /** @return iterable<string, array{string}> functions of PHP that this interpreter does not have, given as a callable */
    public static function provideCallables(): iterable
    {
        yield 'array_map' => ["array_map('passthru', ['echo ran']);"];
        yield 'array_filter' => ["array_filter(['echo ran'], 'passthru');"];
        yield 'usort' => ["\$list = ['echo ran', 'b']; usort(\$list, 'passthru');"];
        yield 'preg_replace_callback' => ["preg_replace_callback('/a/', 'proc_nice', 'a');"];
        yield 'proc_open' => ["array_map('proc_open', ['echo ran'], [[]], [[]]);"];
        yield 'filter_var' => ["filter_var('echo ran', FILTER_CALLBACK, ['options' => 'passthru']);"];
        yield 'modelled as an error' => ["array_map('shell_exec', ['echo ran']);"];
    }

    #[DataProvider('provideCallables')]
    public function testNeverLetsTheHostCallAFunction(string $code): void
    {
        $this->expectException(PhpSourceError::class);
        $this->run_(__FILE__, "<?php var_dump({$this->asExpression($code)});");
    }

    /** The limit of a program is emulated, and must not take away that of the process: a loop would fill the memory of the machine. */
    public function testStaysWithinTheMemoryOfTheProcess(): void
    {
        $program = '<?php ini_set("memory_limit", "10M"); $a = []; for ($i = 0; $i < 400; $i++) { $a[] = str_repeat("a", 1 << 20); } echo "too much";';
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; $i = new TlaPhp\Php\Run\Interpreter(new TlaPhp\Php\Run\Program(' . var_export(__FILE__, true)
            . ', source: ' . var_export($program, true) . '), new TlaPhp\Php\Run\Plain()); $i->isCommandLine = true; $i->runMain(' . var_export(__FILE__, true) . '); echo $i->output;';
        $printed = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -d display_errors=1 -r ' . escapeshellarg($code) . ' 2>&1');
        self::assertStringContainsString('Allowed memory size of 134217728 bytes exhausted', $printed);
        self::assertStringNotContainsString('too much', $printed);
    }

    private function asExpression(string $code): string
    {
        return "(function () { {$code} })()";
    }

    private function run_(string $file, ?string $source = null): string
    {
        $interpreter = new Interpreter(new Program($file, source: $source), new Plain());
        $interpreter->isCommandLine = true;
        $interpreter->runMain($file);
        return $interpreter->output;
    }
}
