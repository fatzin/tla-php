<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Proof;

use PHPUnit\Framework\TestCase;
use TlaPhp\Proof\Simplifier;
use TlaPhp\Proof\Temporal;
use TlaPhp\Proof\Term;

/**
 * Compares the decision procedure with the truth of random formulas in every
 * behavior of two atoms that repeats its last states, up to four states long.
 */
final class TemporalTest extends TestCase
{
    protected function tearDown(): void
    {
        Term::reset();
    }

    public function testAgreesWithSmallBehaviors(): void
    {
        mt_srand(7);
        $atoms = [Term::make('var', [], 'p'), Term::make('var', [], 'q')];
        $behaviors = self::getBehaviors();
        $counts = [0, 0];
        for ($i = 0; $i < 400; $i++) {
            $formula = self::makeFormula($atoms, 3);
            $isValid = (new Temporal(new Simplifier()))->prove([], $formula, 5.0);
            $counterexample = null;
            foreach ($behaviors as $behavior) {
                if (!self::evaluate($formula, $behavior, 0)) {
                    $counterexample = $behavior;
                    break;
                }
            }
            self::assertSame($counterexample === null, $isValid, "{$formula} " . json_encode($counterexample));
            $counts[(int) $isValid]++;
        }
        self::assertGreaterThan(40, min($counts));
    }

    /** @return list<array{list<int>, int}> states, two bits each, and where the last one goes */
    private static function getBehaviors(): array
    {
        $behaviors = [];
        for ($length = 1; $length <= 4; $length++) {
            for ($bits = 0; $bits < 4 ** $length; $bits++) {
                $states = [];
                for ($state = 0; $state < $length; $state++) {
                    $states[] = ($bits >> (2 * $state)) & 3;
                }
                for ($loop = 0; $loop < $length; $loop++) {
                    $behaviors[] = [$states, $loop];
                }
            }
        }
        return $behaviors;
    }

    /** @param list<Term> $atoms */
    private static function makeFormula(array $atoms, int $depth): Term
    {
        if ($depth === 0) {
            $atom = $atoms[mt_rand(0, 1)];
            return Term::equal(mt_rand(0, 3) === 0 ? $atom->prime() : $atom, Term::true());
        }
        $sub = static fn (): Term => self::makeFormula($atoms, $depth - mt_rand(1, $depth));
        return match (mt_rand(0, 7)) {
            0 => Term::not($sub()),
            1 => Term::and([$sub(), $sub()]),
            2, 3 => Term::implies($sub(), $sub()),
            4 => Term::iff($sub(), $sub()),
            5 => Term::make('always', [$sub()]),
            6 => Term::make('eventually', [$sub()]),
            7 => Term::make('leadsto', [$sub(), $sub()]),
        };
    }

    /** @param array{list<int>, int} $behavior */
    private static function evaluate(Term $formula, array $behavior, int $state): bool
    {
        [$states, $loop] = $behavior;
        $next = $state + 1 < count($states) ? $state + 1 : $loop;
        $args = $formula->args;
        $later = [];
        for ($i = $state; !in_array($i, $later, true); $i = $i + 1 < count($states) ? $i + 1 : $loop) {
            $later[] = $i;
        }
        switch ($formula->op) {
            case 'true':
            case 'false':
                return $formula->op === 'true';
            case 'not':
                return !self::evaluate($args[0], $behavior, $state);
            case 'and':
            case 'or':
                foreach ($args as $arg) {
                    if (self::evaluate($arg, $behavior, $state) === ($formula->op === 'or')) {
                        return $formula->op === 'or';
                    }
                }
                return $formula->op === 'and';
            case 'iff':
                return self::evaluate($args[0], $behavior, $state) === self::evaluate($args[1], $behavior, $state);
            case 'always':
                foreach ($later as $other) {
                    if (!self::evaluate($args[0], $behavior, $other)) {
                        return false;
                    }
                }
                return true;
            case 'eventually':
                return !self::evaluate(Term::make('always', [Term::not($args[0])]), $behavior, $state);
            case 'leadsto':
                return self::evaluate(Term::make('always', [Term::implies($args[0], Term::make('eventually', [$args[1]]))]), $behavior, $state);
        }
        $atom = $args[0]->op === 'var' ? $args[0] : $args[1];
        $bit = $atom->name[0] === 'p' ? 1 : 2;
        return ($states[$atom->level === 2 ? $next : $state] & $bit) !== 0;
    }
}
