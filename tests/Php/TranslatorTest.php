<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Translation;
use TlaPhp\Php\TranslationFailure;
use TlaPhp\Php\Translator;

/** The specification itself; FidelityTest checks what it means. */
final class TranslatorTest extends TestCase
{
    private static function translate(string $code): Translation
    {
        $file = tempnam(sys_get_temp_dir(), 'tla-php-');
        self::assertIsString($file);
        try {
            file_put_contents($file, "<?php\nuse TlaPhp\\Php\\Attribute\\{Constraint, Eventually, Fair, Ignore, Invariant, Range, Values};\n{$code}");
            return Translator::translate($file);
        } finally {
            unlink($file);
        }
    }

    public function testWritesAModuleAndItsConfiguration(): void
    {
        $translation = self::translate(<<<'PHP'
            final class Door {
                /** @var int<0, 3> */ private int $opened = 0;
                private bool $next = false;
                public function open(#[Range(1, 2)] int $times): void {
                    if ($this->next) { throw new \LogicException('Open'); }
                    $this->opened = min(3, $this->opened + $times);
                    $this->next = true;
                }
                #[Fair] public function close(): void { $this->next = false; }
                #[Invariant] public function isCounted(): bool { return !$this->next || $this->opened > 0; }
                #[Eventually] public function isClosed(): bool { return !$this->next; }
            }
            PHP);
        self::assertStringContainsString(<<<'TLA'
            \* Door::open(), line 6
            open(times) ==
                IF next
                THEN FALSE (* throws LogicException, line 7 *)
                ELSE /\ opened' = PhpMin(3, opened + times)
                     /\ next' = TRUE
            TLA, $translation->module);
        self::assertStringContainsString("Next ==\n    \\/ \\E times \\in 1..2 : open(times)\n    \\/ close\n", $translation->module);
        self::assertStringContainsString('WF_vars(close)', $translation->module);
        self::assertStringContainsString('opened_type == opened \in 0..3', $translation->module);
        self::assertStringContainsString('isClosed_eventually == <>isClosed', $translation->module);
        self::assertStringEndsWith(<<<'CFG'
            SPECIFICATION Spec
            INVARIANT isCounted
            INVARIANT opened_type
            PROPERTY isClosed_eventually
            \* Any method may be called at any time, so an object never deadlocks.
            CHECK_DEADLOCK FALSE

            CFG, $translation->config);
    }

    public function testSaysWhatIsNotInTheModel(): void
    {
        $translation = self::translate(<<<'PHP'
            class A {
                public int $a = 0;
                public function run(): void { $this->a = 1; }
                public static function make(): self { return new self(); }
                #[Ignore('prints')] public function show(): void { echo $this->a; }
                private function unused(): void { echo 1; }
                public function get(): int { return $this->a; }
            }
            PHP);
        self::assertSame(['A::make() is static', 'A::show() has #[Ignore]: prints'], $translation->skipped);
        self::assertCount(2, $translation->notes);
        self::assertStringContainsString('$a is public, and changes made from outside the class are not modelled', $translation->notes[0]);
        self::assertStringContainsString('A has nothing to check', $translation->notes[1]);
        self::assertSame(['run'], array_keys($translation->actions));
    }

    public function testNotesAnAttributeThatWasNotImported(): void
    {
        $translation = self::translate("class A { private int \$a = 0; #[\\Other\\Invariant] public function ok(): bool { return true; } }");
        self::assertStringContainsString("#[Invariant] is Other\\Invariant, not TLA-PHP's", implode("\n", $translation->notes));
        self::assertSame([], $translation->checks);
    }

    public function testRefusesAnAttributeThatWouldLeaveACheckOut(): void
    {
        $class = static fn (string $attribute): string => "final class A { private int \$a = 0; public function up(): void { \$this->a = 1; } #[Invariant] public function ok(): bool { return true; } {$attribute} public function other(): bool { return false; } }";
        foreach ([
            '#[\\TlaPhp\\Php\\Attribute\\Invarient]' => 'There is no attribute TlaPhp\\Php\\Attribute\\Invarient',
            '#[\\AtEnd]' => 'There is no attribute AtEnd: write `use TlaPhp\\Php\\Attribute\\AtEnd;`',
            '#[\\TlaPhp\\Attribute\\Invariant]' => 'There is no attribute TlaPhp\\Attribute\\Invariant: write `use TlaPhp\\Php\\Attribute\\Invariant;`',
        ] as $attribute => $message) {
            try {
                self::translate($class($attribute));
                self::fail("{$attribute} was accepted");
            } catch (TranslationFailure $failure) {
                self::assertStringContainsString($message, $failure->getMessage());
            }
        }
    }

    public function testRefusesARangeWithNothingInIt(): void
    {
        $this->expectException(TranslationFailure::class);
        $this->expectExceptionMessage('#[Range] needs two integers, the smaller first');
        self::translate("final class A { private int \$a = 0; public function up(#[Range(2, 1)] int \$by): void { \$this->a = \$by; } #[Invariant] public function ok(): bool { return true; } }");
    }

    #[DataProvider('getDefaults')]
    public function testSaysWhenADefaultIsNeverTried(string $parameter, bool $isSaid): void
    {
        $code = "class A { private int \$n = 1; public function set({$parameter}): void { \$this->n = 2; } #[Invariant] public function ok(): bool { return \$this->n > 0; } }";
        $said = array_filter(self::translate($code)->notes, static fn (string $note) => str_contains($note, 'its default is none of them'));
        self::assertCount($isSaid ? 1 : 0, $said);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function getDefaults(): iterable
    {
        yield 'outside a range' => ['#[Range(1, 3)] int $x = 0', true];
        yield 'below zero' => ['#[Range(-3, -1)] int $x = -4', true];
        yield 'inside a range' => ['#[Range(-3, 3)] int $x = -3', false];
        yield 'none of the values' => ['#[Values("a", "b")] string $x = "c"', true];
        yield 'one of the values' => ['#[Values("a", "b")] string $x = "b"', false];
        yield 'null, which is always tried' => ['#[Range(1, 3)] ?int $x = null', false];
        yield 'a boolean' => ['bool $x = false', false];
        yield 'no default' => ['#[Range(1, 3)] int $x', false];
    }

    public function testNotesAPhpDocTypeItCannotUse(): void
    {
        $translation = self::translate("class A { /** @var positive-int|'x' */ private int \$a = 1; #[Invariant] public function ok(): bool { return true; } }");
        self::assertCount(1, $translation->notes);
        self::assertStringContainsString('the PHPDoc type of property $a is not used, only its native type', $translation->notes[0]);
    }

    public function testRenamesWhatTlaPlusReserves(): void
    {
        $translation = self::translate('class A { private int $vars = 0; private int $Len = 0; public function Init(#[Values(1, 2)] int $EXCEPT): void { $this->vars = $EXCEPT; $this->Len = 1; } }');
        self::assertNotContains('vars', array_keys($translation->properties));
        self::assertNotContains('Len', array_keys($translation->properties));
        self::assertNotContains('Init', array_keys($translation->actions));
        self::assertSame(['vars', 'Len'], array_values(array_map(static fn ($property) => $property->name, $translation->properties)));
    }

    public function testReportsOneErrorForEachMember(): void
    {
        try {
            self::translate("class A { private int \$a = 0;\npublic function one(): void { echo 1; echo 2; }\npublic function two(): void { print 1; } }");
            self::fail('It was translated');
        } catch (TranslationFailure $failure) {
            self::assertSame([4, 5], array_map(static fn ($error) => $error->phpLine, $failure->errors));
        }
    }

    public function testDoesNotRunTheCode(): void
    {
        $file = sys_get_temp_dir() . '/tla-php-' . bin2hex(random_bytes(6));
        self::translate("file_put_contents('{$file}', 'ran'); class A { private int \$a = 0; }");
        self::assertFileDoesNotExist($file);
    }
}
