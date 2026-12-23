<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Eval;

use PHPUnit\Framework\TestCase;
use TlaPhp\Config\ConfigParser;
use TlaPhp\Error\TlaAssumptionError;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\Model;
use TlaPhp\Syntax\Parser;
use TlaPhp\Tests\Support\ChecksSpecifications;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\Values;

final class ModelTest extends TestCase
{
    use ChecksSpecifications;

    private static function load(): Model
    {
        return Model::load(__DIR__ . '/../fixtures/eval/Main.tla');
    }

    private static function format(Model $model, string $expression): string
    {
        return Values::format($model->evaluate($expression));
    }

    public function testBindsConstantsFromTheConfig(): void
    {
        $model = self::load();
        self::assertSame('3', self::format($model, 'N'));
        self::assertSame('{p1, p2}', self::format($model, 'Procs'));
        self::assertSame('4', self::format($model, 'Combined'));
    }

    public function testUsesExtendedModules(): void
    {
        $model = self::load();
        self::assertSame('12', self::format($model, 'Quad(3)'));
        self::assertSame('120', self::format($model, 'fact[5]'));
    }

    public function testChecksAssumptions(): void
    {
        self::load()->checkAssumptions();
        self::assertSame('TRUE', self::format(self::load(), 'NIsSmall'));

        $module = Parser::parseModule("---- MODULE A ----\nEXTENDS Naturals\nCONSTANT N\nASSUME Big == N > 5\n====");
        $model = new Model($module, ConfigParser::parse('CONSTANT N = 3'));
        $this->expectException(TlaAssumptionError::class);
        $this->expectExceptionMessage('Assumption Big is false.');
        $model->checkAssumptions();
    }

    public function testRequiresEveryConstant(): void
    {
        $module = Parser::parseModule("---- MODULE A ----\nCONSTANTS N, M\n====");
        $this->expectException(TlaConfigError::class);
        $this->expectExceptionMessage('The constant parameter M is not assigned a value');
        new Model($module, ConfigParser::parse('CONSTANT N = 3'));
    }

    public function testEvaluatesInstancesWithSubstitutions(): void
    {
        $model = self::load();
        $model->evaluator->setStates(['x' => IntValue::of(0), 'box' => IntValue::of(2)]);
        self::assertSame('TRUE', self::format($model, 'C!TypeOK'));
        self::assertSame('FALSE', self::format($model, 'Ch({0, 1})!TypeOK'));
        self::assertSame('0..3', self::format($model, 'C!Data'));
    }

    public function testEvaluatesActionsOnAPairOfStates(): void
    {
        $model = self::load();
        $state = ['x' => IntValue::of(0), 'box' => IntValue::of(1)];
        $model->evaluator->setStates($state, ['x' => IntValue::of(1), 'box' => IntValue::of(1)]);
        self::assertSame('TRUE', self::format($model, 'Next'));
        self::assertSame('TRUE', self::format($model, '[Next]_<<x, box>>'));
        self::assertSame('FALSE', self::format($model, 'C!Changed'));
        self::assertSame('TRUE', self::format($model, 'C!Send(1)'));

        $model->evaluator->setStates($state, $state);
        self::assertSame('FALSE', self::format($model, 'Next'));
        self::assertSame('TRUE', self::format($model, '[Next]_<<x, box>>'));
        self::assertSame('FALSE', self::format($model, '<<Next>>_<<x, box>>'));
    }

    public function testVariablesNeedAState(): void
    {
        $this->expectException(TlaEvaluationError::class);
        $this->expectExceptionMessage('The variable `x` has no value in a constant expression');
        self::load()->evaluate('x + 1');
    }

    public function testHidesNothingFromAnInstanceButItsDeclarations(): void
    {
        $model = self::load();
        $this->expectException(TlaEvaluationError::class);
        $this->expectExceptionMessage('Unknown operator `Data`');
        $model->evaluate('Data');
    }

    /** The level of each was once taken from the other while that was not known yet, and a variable passed for a constant. */
    public function testOperatorsThatCallEachOtherReadTheStateTheyAreIn(): void
    {
        [$result] = self::check(<<<'TLA'
            ---- MODULE Mutual ----
            EXTENDS Naturals
            VARIABLE x
            RECURSIVE A(_), B(_)
            A(n) == IF n = 0 THEN x ELSE B(n - 1)
            B(n) == A(n)
            Init == x = 0
            Next == x < 3 /\ x' = x + 1
            First == A(2) >= 0
            Second == B(2) = x
            ====
            TLA, "INIT Init\nNEXT Next\nINVARIANT First\nINVARIANT Second\nCHECK_DEADLOCK FALSE\n");
        self::assertCounts([0, 4, 4, 4], $result);
    }
}
