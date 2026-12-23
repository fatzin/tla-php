<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/** What is known and wanted at one point of a proof. Copied when a proof goes inside a step. */
final class Context
{
    /** @var array<string, Term|Operator|LocalDefinition> */
    public array $names = [];
    /** @var array<string, true> definitions that need not be cited; see Elaborator::nameOf */
    public array $visible = [];
    /** @var list<Fact> facts that need not be cited */
    public array $usable = [];
    /** @var array<string, list<Fact>|string> facts by the name of their step, or why one cannot be used */
    public array $steps = [];
    public ?Term $goal = null;
    /** Whether everything assumed so far holds in all later states too. */
    public bool $isLasting = true;

    /** Whether ENABLED of an action is to be replaced by the existence of a next state. */
    public bool $expandsEnabled = false;

    /** Assumes a formula. */
    public function assume(Term $formula): Fact
    {
        $lasts = self::lasts($formula);
        $this->isLasting = $this->isLasting && $lasts;
        return new Fact($formula, $lasts);
    }

    /** Whether a formula that holds now holds in all later states. */
    private static function lasts(Term $formula): bool
    {
        if ($formula->level === 0 || in_array($formula->op, ['always', 'wf', 'sf'], true)) {
            return true;
        }
        if ($formula->op !== 'and') {
            return false;
        }
        foreach ($formula->args as $part) {
            if (!self::lasts($part)) {
                return false;
            }
        }
        return true;
    }
}
