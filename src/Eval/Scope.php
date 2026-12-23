<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Syntax\Ast\Theorem;

/**
 * The names visible inside one instance of a module.
 *
 * Extended modules share their extender's scope. An instantiated module gets its
 * own scope, whose constants and variables are replaced by the WITH
 * substitutions, or by the same names in the parent scope.
 */
final class Scope
{
    /** @var array<string, Entry> */
    public array $entries = [];
    /** @var array<string, Substitution> */
    public array $substitutions = [];
    /** @var array<string, true> Modules already added to this scope. */
    public array $modules = [];
    /** @var array<string, array{Module, Scope}> the modules written inside those of this scope, and where */
    public array $nested = [];
    /** @var array<string, true> names defined with LOCAL, which users of the module do not see */
    public array $locals = [];
    /**
     * For the scope of an extended module with LOCAL definitions: the scope it
     * is extended into, which has its constants, variables and other definitions.
     */
    public ?Scope $extender = null;
    /** @var list<array{Assume, Scope}> with the scope each is evaluated in */
    public array $assumptions = [];
    /** @var array<string, array{Theorem, Scope}> by name or position, when the module was read with its proofs */
    public array $theorems = [];
    /**
     * An instance of a module that declares constants or variables: its
     * definitions are new ones, as SANY makes them, which configuration
     * overrides of the originals do not reach.
     */
    public bool $isParametric = false;
    /** @var array<string, Entry> names already resolved; see Evaluator::invalidateResolutions */
    public array $resolved = [];
    public int $resolvedGeneration = 0;
    /** @var array<string, DefinedOperator> names of subexpressions such as `Inv!2`; see Selectors */
    public array $selected = [];
    /** @var array<int, array{\Closure, object}> compiled expressions and their nodes, by object id; see Evaluator::evaluate */
    public array $compiled = [];
    /** @var array<string, \Closure> by name, code for what an instance puts in place of a constant or variable; see Compiler::compileSubstituted */
    public array $substituted = [];

    public function __construct(
        public readonly string $moduleName,
        public readonly ?Scope $parent,
        /** The root scope: its constants come from the model configuration and its variables from the state. */
        public readonly ?Model $model = null,
    ) {
    }

    public function isParametric(): bool
    {
        return $this->isParametric || ($this->extender !== null && $this->extender->isParametric());
    }

    public function isRoot(): bool
    {
        return $this->model !== null;
    }
}
