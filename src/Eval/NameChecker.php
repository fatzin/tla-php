<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\ConstantDecl;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\Instance;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Syntax\Ast\NestedModule;
use TlaPhp\Syntax\Ast\Node;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecursiveDecl;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Theorem;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Ast\Unit;
use TlaPhp\Syntax\Ast\VariableDecl;
use TlaPhp\Syntax\Span;

/**
 * Checks the names of a module before anything is evaluated, with SANY's rules:
 *
 * - a name is defined or declared above where it is used, except for the
 *   operators that a RECURSIVE statement announces;
 * - no name is defined twice where both are visible, not even a bound variable
 *   that has the name of an operator;
 * - INSTANCE gives a value to every constant and variable of its module, and to
 *   nothing else;
 * - an operator is given as many arguments as it has parameters.
 *
 * What SANY only warns about, such as two extended modules that define the same
 * name, is accepted.
 */
final class NameChecker
{
    /** What needs no definition. */
    private const array BUILTIN = [
        '=>', '<=>', '~>', '-+->', '/\\', '\/', '=', '/=', '\in', '\notin', '\subseteq', '\\', '\cap', '\cup', '\cdot', '\X',
        'BOOLEAN', 'STRING', "'", '~', '[]', '<>', 'ENABLED', 'UNCHANGED', 'SUBSET', 'UNION', 'DOMAIN',
    ];

    private const string CONSTANT = 'constant';
    private const string VARIABLE = 'variable';
    private const string OPERATOR = 'operator';
    /** Announced by RECURSIVE and not yet defined. */
    private const string ANNOUNCED = 'announced';

    /**
     * What the users of each module see: for every name its kind, where it is and
     * the number of parameters of each of its parameters, null when unknown.
     *
     * @var array<string, array<string, array{string, ?Span, ?list<int>}>>
     */
    private array $exports = [];
    /** @var array<string, array<string, array{string, ?Span, ?list<int>}>> what each module itself sees at its end */
    private array $visible = [];
    /** @var array<string, true> names of the modules being read */
    private array $open = [];

    public function __construct(private readonly ModuleLoader $loader)
    {
    }

    public function check(Module $module): void
    {
        $this->checkModule($module, [], []);
    }

    /** Checks an expression that is not part of the module, written with the names seen at its end. */
    public function checkExpression(Expr $expr, Module $module): void
    {
        $this->checkModule($module, [], []);
        $this->checkNode($expr, $this->visible[$module->name], []);
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names those around a nested module
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested the modules written so far, and the names around each
     * @return array<string, array{string, ?Span, ?list<int>}> the names that users of the module see
     */
    private function checkModule(Module $module, array $names, array $nested): array
    {
        if (isset($this->open[$module->name])) {
            throw new TlaSyntaxError("Module {$module->name} uses itself", $module->span);
        }
        $this->open[$module->name] = true;
        foreach ($module->extends as $name) {
            $names += $this->getExports($name, $nested, $module->span);
        }
        $locals = [];
        foreach ($module->units as $unit) {
            if ($module->isBundled && ($unit instanceof OperatorDef || $unit instanceof FunctionDef || $unit instanceof Theorem)) {
                // Read by SANY already, some with other versions of the standard modules.
                if ($unit->name !== null) {
                    unset($names[$unit->name]);
                    self::add($names, $unit->name, $unit->span, self::OPERATOR, $unit instanceof OperatorDef ? array_map(static fn (OpDecl $param): int => $param->arity, $unit->params) : []);
                    $locals += !$unit instanceof Theorem && $unit->isLocal ? [$unit->name => true] : [];
                }
                continue;
            }
            if ($unit instanceof NestedModule) {
                $this->checkModule($unit->module, $names, $nested);
                $nested[$unit->module->name] = [$unit->module, $names];
                continue;
            }
            $before = $names;
            $this->checkUnit($unit, $names, $nested);
            if (($unit instanceof OperatorDef || $unit instanceof FunctionDef || $unit instanceof Instance) && $unit->isLocal) {
                $locals += array_diff_key($names, $before);
            }
        }
        if (!$module->isBundled) {
            self::requireDefined($names, []);
        }
        unset($this->open[$module->name]);
        $this->visible[$module->name] = $names;
        return array_diff_key($names, $locals);
    }

    /**
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     * @return array<string, array{string, ?Span, ?list<int>}>
     */
    private function getExports(string $name, array $nested, Span $span): array
    {
        if (isset($nested[$name])) {
            return $this->checkModule($nested[$name][0], $nested[$name][1], $nested);
        }
        if (!isset($this->exports[$name])) {
            $builtins = StandardModules::get($name);
            $this->exports[$name] = $builtins !== null
                ? array_map(static fn (Entry $_entry): array => [self::OPERATOR, null, null], $builtins)
                : $this->checkModule($this->loader->getModule($name, $span), [], []);
        }
        return $this->exports[$name];
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     */
    private function checkUnit(Unit $unit, array &$names, array $nested): void
    {
        switch ($unit::class) {
            case ConstantDecl::class:
                foreach ($unit->constants as $constant) {
                    // SANY only warns about a declaration that is repeated.
                    if (($names[$constant->name][0] ?? null) !== self::CONSTANT) {
                        self::add($names, $constant->name, $constant->span, self::CONSTANT, array_fill(0, $constant->arity, 0));
                    }
                }
                break;
            case VariableDecl::class:
                foreach ($unit->names as $name) {
                    if (($names[$name][0] ?? null) !== self::VARIABLE) {
                        self::add($names, $name, $unit->span, self::VARIABLE);
                    }
                }
                break;
            case RecursiveDecl::class:
                foreach ($unit->operators as $operator) {
                    self::add($names, $operator->name, $operator->span, self::ANNOUNCED, array_fill(0, $operator->arity, 0));
                }
                break;
            case OperatorDef::class:
                $inner = $names;
                foreach ($unit->params as $param) {
                    self::add($inner, $param->name, $param->span, self::OPERATOR, array_fill(0, $param->arity, 0));
                }
                if (isset($inner[$unit->name]) && !isset($names[$unit->name])) {
                    self::add($inner, $unit->name, $unit->span);
                }
                $arities = array_map(static fn (OpDecl $param): int => $param->arity, $unit->params);
                [$kind, , $announced] = $names[$unit->name] ?? [null, null, null];
                if ($kind === self::ANNOUNCED && count((array) $announced) === count($arities)) {
                    // SANY compares only the last parameter with what was announced.
                    if ($arities !== [] && $arities[count($arities) - 1] !== 0) {
                        throw new TlaSyntaxError("`{$unit->name}` was announced with RECURSIVE, so SANY does not accept an operator as its last parameter: put it first", $unit->span);
                    }
                    // A recursive call may pass on an operator parameter.
                    $inner[$unit->name][2] = $arities;
                }
                $this->checkNode($unit->body, $inner, $nested);
                self::define($names, $unit->name, $unit->span, $arities);
                break;
            case FunctionDef::class:
                self::define($names, $unit->name, $unit->span);
                $this->checkNode($unit->body, $this->bind($unit->bounds, $names, $nested), $nested);
                break;
            case Instance::class:
                $this->checkInstance($unit, $names, $nested);
                break;
            case Assume::class:
                $this->checkNode($unit->body, $names, $nested);
                if ($unit->name !== null) {
                    self::add($names, $unit->name, $unit->span);
                }
                break;
            case Theorem::class:
                // What proofs and their assumptions declare is for the prover.
                if ($unit->sequent === null) {
                    $this->checkNode($unit->body, $names, $nested);
                }
                if ($unit->name !== null) {
                    self::add($names, $unit->name, $unit->span);
                }
                break;
        }
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     */
    private function checkInstance(Instance $instance, array &$names, array $nested): void
    {
        $exports = $this->getExports($instance->module, $nested, $instance->span);
        if (isset($nested[$instance->module])) {
            // The names around a nested module are not its own.
            $exports = array_diff_key($exports, $nested[$instance->module][1]);
        }
        $inner = $names;
        foreach ($instance->params as $param) {
            self::add($inner, $param->name, $param->span);
        }
        foreach ($instance->substitutions as $name => $value) {
            if (!in_array($exports[$name][0] ?? null, [self::CONSTANT, self::VARIABLE], true)) {
                throw new TlaSyntaxError("INSTANCE cannot replace `{$name}`: module {$instance->module} has no constant or variable with this name", $instance->span);
            }
            $this->checkArgument($value, count($exports[$name][2] ?? []), $inner, $nested);
        }
        foreach ($exports as $name => [$kind]) {
            if ($kind !== self::OPERATOR && !isset($instance->substitutions[$name]) && !isset($inner[$name])) {
                throw new TlaSyntaxError("INSTANCE {$instance->module} gives no value to its {$kind} `{$name}`, and nothing here has this name", $instance->span);
            }
        }
        if ($instance->name !== null) {
            self::add($names, $instance->name, $instance->span);
            return;
        }
        foreach ($exports as $name => $export) {
            if ($export[0] === self::OPERATOR) {
                $names[$name] ??= $export;
            }
        }
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     */
    private function checkNode(Node $node, array $names, array $nested): void
    {
        switch ($node::class) {
            case OpApply::class:
                $first = $node->prefix[0] ?? $node;
                self::requireName(strstr($first->name, '!', true) ?: $first->name, $names, $first->span);
                if ($node->prefix === [] && $first->name === $node->name) {
                    $params = $names[$node->name][2] ?? null;
                    if ($params !== null && count($params) !== count($node->args)) {
                        throw new TlaSyntaxError("`{$node->name}` takes " . self::count(count($params)) . ', not ' . count($node->args), $node->span);
                    }
                    foreach ($node->args as $position => $arg) {
                        $this->checkArgument($arg, $params === null ? null : $params[$position], $names, $nested);
                    }
                    return;
                }
                foreach ([...$node->prefix, $node] as $part) {
                    foreach ($part->args as $arg) {
                        $this->checkArgument($arg, null, $names, $nested);
                    }
                }
                return;
            case Binary::class:
            case Unary::class:
            case Postfix::class:
                self::requireName($node->operator, $names, $node->span);
                break;
            case Quantified::class:
            case FunctionCtor::class:
                $this->checkNode($node->body, $this->bind($node->bounds, $names, $nested), $nested);
                return;
            case SetMap::class:
                $this->checkNode($node->element, $this->bind($node->bounds, $names, $nested), $nested);
                return;
            case SetFilter::class:
                $this->checkNode($node->predicate, $this->bind([$node->bound], $names, $nested), $nested);
                return;
            case Choose::class:
                $this->checkNode($node->body, $this->bind([$node->bound], $names, $nested), $nested);
                return;
            case TemporalQuantified::class:
            case Lambda::class:
                foreach ($node instanceof Lambda ? $node->params : $node->names as $name) {
                    self::add($names, $name, $node->span);
                }
                $this->checkNode($node->body, $names, $nested);
                return;
            case LetIn::class:
                $before = $names;
                foreach ($node->definitions as $definition) {
                    $this->checkUnit($definition, $names, $nested);
                }
                self::requireDefined($names, $before);
                $this->checkNode($node->body, $names, $nested);
                return;
        }
        $this->checkNodes(get_object_vars($node), $names, $nested);
    }

    /**
     * An argument of an operator, which is the name of another operator, or a
     * LAMBDA, where the parameter has parameters.
     *
     * @param int|null $arity of the parameter, null when unknown
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     */
    private function checkArgument(Node $arg, ?int $arity, array $names, array $nested): void
    {
        $isName = $arg instanceof OpApply && $arg->args === [] && $arg->prefix === [];
        if ($isName && $arity !== 0) {
            self::requireName(strstr($arg->name, '!', true) ?: $arg->name, $names, $arg->span);
            $given = isset($names[$arg->name][2]) ? count($names[$arg->name][2]) : null;
        } else {
            $this->checkNode($arg, $names, $nested);
            $given = $arg instanceof Lambda ? count($arg->params) : ($arg instanceof OpApply && $arg->prefix !== [] ? null : 0);
        }
        if ($arity !== null && $given !== null && $arity !== $given && ($arity > 0 || $given > 0)) {
            $expected = $arity === 0 ? 'a value' : 'an operator with ' . self::count($arity);
            throw new TlaSyntaxError("This argument must be {$expected}", $arg instanceof Expr ? $arg->span : null);
        }
    }

    private static function count(int $arity): string
    {
        return $arity === 1 ? '1 argument' : "{$arity} arguments";
    }

    /**
     * @param array<mixed> $values
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     */
    private function checkNodes(array $values, array $names, array $nested): void
    {
        foreach ($values as $value) {
            if ($value instanceof Node) {
                $this->checkNode($value, $names, $nested);
            } elseif (is_array($value)) {
                $this->checkNodes($value, $names, $nested);
            }
        }
    }

    /**
     * The names inside a binder; the sets are outside of it.
     *
     * @param list<Bound> $bounds
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{Module, array<string, array{string, ?Span, ?list<int>}>}> $nested
     * @return array<string, array{string, ?Span, ?list<int>}>
     */
    private function bind(array $bounds, array $names, array $nested): array
    {
        foreach ($bounds as $bound) {
            if ($bound->set !== null) {
                $this->checkNode($bound->set, $names, $nested);
            }
        }
        foreach ($bounds as $bound) {
            foreach ($bound->names as $name) {
                self::add($names, $name, $bound->span);
            }
        }
        return $names;
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param list<int> $params
     */
    private static function define(array &$names, string $name, Span $span, array $params = []): void
    {
        [$kind, , $announced] = $names[$name] ?? [null, null, null];
        if ($kind === self::ANNOUNCED) {
            if (count((array) $announced) !== count($params)) {
                throw new TlaSyntaxError("`{$name}` was announced with " . self::count(count((array) $announced)) . ', not ' . count($params), $span);
            }
            unset($names[$name]);
        }
        self::add($names, $name, $span, self::OPERATOR, $params);
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param list<int> $params
     */
    private static function add(array &$names, string $name, Span $span, string $kind = self::OPERATOR, array $params = []): void
    {
        if (isset($names[$name])) {
            $other = $names[$name][1];
            throw new TlaSyntaxError("`{$name}` is already defined or declared" . ($other === null ? ' by a standard module' : ", at {$other}"), $span);
        }
        $names[$name] = [$kind, $span, $params];
    }

    /** @param array<string, array{string, ?Span, ?list<int>}> $names */
    private static function requireName(string $name, array $names, Span $span): void
    {
        if (!isset($names[$name]) && !in_array($name, self::BUILTIN, true)) {
            throw new TlaSyntaxError("Unknown operator `{$name}`: a name must be defined or declared above its first use, or announced with RECURSIVE", $span);
        }
    }

    /**
     * @param array<string, array{string, ?Span, ?list<int>}> $names
     * @param array<string, array{string, ?Span, ?list<int>}> $before those of the expression around a LET
     */
    private static function requireDefined(array $names, array $before): void
    {
        foreach ($names as $name => [$kind, $span]) {
            if ($kind === self::ANNOUNCED && $span !== null && !isset($before[$name])) {
                throw new TlaSyntaxError("`{$name}` is announced with RECURSIVE but never defined", $span);
            }
        }
    }
}
