<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Syntax\Ast\At;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\Instance;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\RecursiveDecl;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Evaluates TLA+ expressions to values, following TLC. Compiler turns each
 * expression into PHP closures; this class holds the states they read and
 * what they share at run time: calls, LET, instances and recursive functions.
 *
 * Locals map a name to a Value (a bound variable), an OperatorValue (an
 * operator parameter or a LET operator), or a LetThunk (a LET definition
 * without parameters).
 *
 * Operator arguments are evaluated before the call. TLC evaluates them lazily;
 * the difference only shows when an unused argument fails to evaluate.
 */
final class Evaluator
{
    /** How many results of calls to one operator are kept; see callConstantOperator. */
    private const int MAX_RESULTS = 512;

    /** @var array<string, Value>|null The current state's variables, or null in a constant expression. */
    public ?array $state = null;
    /** @var array<string, Value>|null The next state's variables, when evaluating an action. */
    public ?array $next = null;
    /** A number for each: while it is the same, what was evaluated in the state has not changed. */
    public int $stateNumber = 0;
    public int $nextNumber = 0;
    private int $lastNumber = 0;
    /** @var array<int, LazyFunctionValue> Top-level recursive functions, per state. */
    public array $functionCache = [];
    /** @var array<int|string, Value> TLCGet/TLCSet registers. */
    public array $registers = [];
    /**
     * Definitions the configuration replaces (`Op <- Def`, `Op = v`), by
     * identity: TLC replaces the definition itself, so the replacement holds
     * wherever it is imported by EXTENDS, and for standard-module operators
     * everywhere. Definitions of an instance with substitutions are new ones,
     * as in SANY, and keep their meaning.
     *
     * @var array<int, Entry>
     */
    public array $overrides = [];
    /**
     * `Op <- [Mod]Def` and `Op = [Mod]v`: the definition of Op in module Mod,
     * in every instance of Mod.
     *
     * @var array<int, Entry>
     */
    public array $scopedOverrides = [];
    /**
     * Constants of instantiated modules given by the configuration
     * (`N = [Mod]v`, `N <- [Mod]Def`), by module name.
     *
     * @var array<string, array<string, Value|OperatorValue>>
     */
    public array $scopedConstants = [];
    /**
     * Answers `TLCGet("level")` and the other statistics while checking.
     *
     * @var (\Closure(string): ?Value)|null
     */
    public ?\Closure $statistics = null;
    /** How many primes surround what is being evaluated: 1 inside `e'`, where TLCGet("level") is that of the next state. */
    public int $primes = 0;
    /** Set by TLCSet("exit", TRUE): the search ends as if it were complete. */
    public bool $isStopRequested = false;
    /**
     * Decides `ENABLED A` in the current state; set by the model checker.
     *
     * @var (\Closure(Expr, Scope, array<string, mixed>): bool)|null
     */
    public ?\Closure $enabled = null;
    /**
     * The instance whose variables have values of their own in the states, under
     * the names of independentName, instead of those of their substitutions.
     */
    public ?Scope $independent = null;
    private ?Levels $levels = null;
    private ?Levels $strictLevels = null;
    private ?Levels $effects = null;
    /** @var \WeakMap<Instance, \WeakMap<Scope, NamedInstance>>|null */
    private ?\WeakMap $letInstances = null;
    /** @var \WeakMap<object, array<string, true>>|null see getNames */
    private ?\WeakMap $names = null;
    /** @var \WeakMap<Instance, array<int, true>>|null see getVariableParams */
    private ?\WeakMap $variableParams = null;
    /** @var \WeakMap<NamedInstance, Scope>|null see getGenericScope */
    private ?\WeakMap $genericScopes = null;
    public readonly Compiler $compiler;
    /** Counts evaluations when it is set, which must be before anything is evaluated. */
    public ?Coverage $coverage = null;
    public Randomness $randomness;
    /** See invalidateResolutions. */
    private int $generation = 1;

    private const int WRITES_AFTER_MILLISECONDS = 250;
    /** Whether what is compiled may still be forgotten; see writeWhenSlow. */
    public bool $mayWrite;
    private int $writesAt;
    /** @var array<int, Scope> those with compiled code */
    private array $compiledScopes = [];
    /** @var list<DefinedOperator> those with compiled code */
    private array $compiledEntries = [];

    /** @var array<string, true> places where a warning was already given */
    public array $warned = [];

    /** @param \Closure(string): void $output where Print and PrintT write */
    public function __construct(public \Closure $output)
    {
        $this->compiler = new Compiler($this);
        // 0 for never and 1 for from the start: the way to tell whether an answer depends on how it was computed.
        $setting = getenv('TLA_PHP_WRITE');
        $this->mayWrite = $setting !== '0';
        $this->compiler->isWriting = $setting === '1';
        $this->writesAt = $setting === '1' ? 0 : hrtime(true) + self::WRITES_AFTER_MILLISECONDS * 1000000;
        $this->randomness = new Randomness(random_int(0, IntValue::MAX));
    }

    /**
     * @param array<string, Value>|null $state
     * @param array<string, Value>|null $next
     */
    public function setStates(?array $state, ?array $next = null): void
    {
        if ($state !== $this->state) {
            $this->state = $state;
            $this->stateNumber = ++$this->lastNumber;
            $this->functionCache = [];
        }
        if ($next !== $this->next) {
            $this->next = $next;
            $this->nextNumber = ++$this->lastNumber;
            $this->functionCache = [];
        }
    }

    /**
     * The value of an expression. It is compiled the first time it is evaluated
     * in a scope; the names in `$locals` are always the ones bound around it.
     *
     * @param array<string, mixed> $locals
     */
    public function evaluate(Expr $expr, Scope $scope, array $locals = []): Value
    {
        return $this->compiled($expr, $scope, $locals)($locals);
    }

    /** @param array<string, mixed> $locals */
    public function evaluateBool(Expr $expr, Scope $scope, array $locals = []): bool
    {
        return $this->toBool($this->evaluate($expr, $scope, $locals), $expr);
    }

    /**
     * @param array<string, mixed> $locals
     * @return \Closure(array<string, mixed>): Value
     */
    private function compiled(Expr|FunctionDef $node, Scope $scope, array $locals): \Closure
    {
        $id = spl_object_id($node);
        if (isset($scope->compiled[$id])) {
            return $scope->compiled[$id][0];
        }
        $env = array_fill_keys(array_keys($locals), true);
        $code = $node instanceof FunctionDef
            ? $this->compiler->compileRecursiveFunction($node->bounds, $node->body, $scope, $env)
            : $this->compiler->make($node, $scope, $env);
        $this->compiledScopes[spl_object_id($scope)] = $scope;
        if ($node instanceof FunctionDef && $this->coverage !== null) {
            $code = $this->coverage->counting($node, $code);
        }
        // Keeping the node alive keeps its id its own.
        $scope->compiled[$id] = [$code, $node];
        return $code;
    }

    /**
     * Once a model has run for a while, code is written as PHP, which takes
     * longer to make and less to run. What was compiled is forgotten, and made
     * again when it is evaluated.
     */
    public function writeWhenSlow(): void
    {
        if (!$this->mayWrite || (hrtime(true) < $this->writesAt)) {
            return;
        }
        $this->mayWrite = false;
        if ($this->coverage !== null) {
            return;
        }
        $this->compiler->isWriting = true;
        foreach ($this->compiledScopes as $scope) {
            $scope->compiled = [];
            $scope->substituted = [];
        }
        foreach ($this->compiledEntries as $entry) {
            $entry->code = null;
        }
        $this->compiledScopes = $this->compiledEntries = [];
    }

    /**
     * Runs code with other current and next states.
     *
     * @param array<string, Value>|null $state
     * @param array<string, Value>|null $next
     * @param \Closure(array<string, mixed>): Value $code
     * @param array<string, mixed> $locals
     * @param array{int, int}|null $numbers of the two states, when they have them
     */
    public function inStates(?array $state, ?array $next, \Closure $code, array $locals, ?array $numbers = null): Value
    {
        $savedState = $this->state;
        $savedNext = $this->next;
        $savedCache = $this->functionCache;
        $savedNumbers = [$this->stateNumber, $this->nextNumber];
        $this->state = $state;
        $this->next = $next;
        $this->functionCache = [];
        [$this->stateNumber, $this->nextNumber] = $numbers ?? [++$this->lastNumber, ++$this->lastNumber];
        try {
            return $code($locals);
        } finally {
            $this->state = $savedState;
            $this->next = $savedNext;
            $this->functionCache = $savedCache;
            [$this->stateNumber, $this->nextNumber] = $savedNumbers;
        }
    }

    // Names and operator calls

    /**
     * The value of a LET definition or a lazy argument. The cached value is
     * reused only in the states it was computed in: while generating states,
     * the next state grows as variables are assigned.
     */
    public function force(LetThunk $thunk): Value
    {
        if ($this->hasValue($thunk)) {
            return $thunk->value;
        }
        $thunk->code ??= $this->compiled($thunk->body, $thunk->scope, $thunk->locals);
        $value = ($thunk->code)($thunk->locals);
        $thunk->stateNumber = $this->stateNumber;
        $thunk->nextNumber = $this->nextNumber;
        if ($this->coverage !== null) {
            $thunk->state = $this->state;
            $thunk->next = $this->next;
        }
        return $thunk->value = $value;
    }

    /** @phpstan-assert-if-true Value $thunk->value */
    private function hasValue(LetThunk $thunk): bool
    {
        return $thunk->value !== null && (($thunk->stateNumber === $this->stateNumber && $thunk->nextNumber === $this->nextNumber)
            || $this->coverage !== null && self::isPartOf($thunk->state, $this->state) && self::isPartOf($thunk->next, $this->next));
    }

    /**
     * Whether a state only lacks variables that another has: what was evaluated
     * in it is the same in the other. TLC looks at this, so -coverage does.
     *
     * @param array<string, Value>|null $part
     * @param array<string, Value>|null $whole
     */
    private static function isPartOf(?array $part, ?array $whole): bool
    {
        if ($part === null || $whole === null) {
            return $part === $whole;
        }
        foreach ($part as $variable => $value) {
            if (($whole[$variable] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Finds the entry an OpApply names, following `I!N!Op` instance prefixes.
     *
     * @param array<string, mixed> $locals
     * @return array{string, Entry}
     */
    public function resolve(OpApply $expr, Scope $scope, array $locals): array
    {
        return [$expr->name, $this->resolveEntry($expr, $scope, $locals)];
    }

    /**
     * Bumped when the configuration changes what names resolve to; each scope
     * then forgets the names it resolved.
     */
    public function invalidateResolutions(): void
    {
        $this->generation++;
    }

    /** @param array<string, mixed> $locals */
    private function resolveEntry(OpApply $expr, Scope $scope, array $locals): Entry
    {
        if ($expr->prefix === []) {
            if ($scope->resolvedGeneration !== $this->generation) {
                $scope->resolved = [];
                $scope->resolvedGeneration = $this->generation;
            }
            return $scope->resolved[$expr->name] ??= $this->lookUp($expr, $scope);
        }
        foreach ($expr->prefix as $index => $segment) {
            $instance = $index === 0 && ($locals[$segment->name] ?? null) instanceof NamedInstance
                ? $locals[$segment->name]
                : ($scope->entries[$segment->name] ?? null);
            if ($instance instanceof DefinedOperator && $segment->args === [] && !isset($locals[$segment->name])) {
                // `Op!label`, which reads as an operator of an instance.
                $steps = array_map(static fn (OpApply $step) => $step->name, array_slice($expr->prefix, $index));
                return $this->lookUp(new OpApply(implode('!', [...$steps, $expr->name]), $expr->args, [], $expr->span), $scope);
            }
            if (!$instance instanceof NamedInstance) {
                throw new TlaEvaluationError("`{$segment->name}` is not an instance", $segment->span);
            }
            $variableParams = $segment->args === [] ? [] : $this->getVariableParams($instance);
            $args = [];
            foreach ($segment->args as $position => $arg) {
                $args[] = isset($variableParams[$position])
                    ? $this->makeArgument($arg, $scope, $locals)
                    : $this->evaluate($arg, $scope, $locals);
            }
            $scope = $this->getInstanceScope($instance, $args);
        }
        return $this->lookUp($expr, $scope);
    }

    private function lookUp(OpApply $expr, Scope $scope): Entry
    {
        $entry = $scope->entries[$expr->name] ?? StandardModules::getCore($expr->name) ?? $this->lookUpSelected($expr->name, $scope, $expr->span);
        if ($entry === null) {
            throw new TlaEvaluationError("Unknown operator `{$expr->name}`", $expr->span);
        }
        if ($this->overrides !== [] || $this->scopedOverrides !== []) {
            $entry = $this->overrides[self::identity($entry)]
                ?? $this->scopedOverrides[self::definitionIdentity($entry)]
                ?? $entry;
        }
        return $entry;
    }

    /** The operator that the name of a subexpression stands for; see Selectors. */
    private function lookUpSelected(string $name, Scope $scope, Span $span): ?DefinedOperator
    {
        $steps = explode('!', $name);
        if (count($steps) === 1) {
            return null;
        }
        if (!isset($scope->selected[$name])) {
            $entry = $scope->entries[$steps[0]] ?? null;
            if (!$entry instanceof DefinedOperator) {
                throw new TlaEvaluationError($entry === null ? "Unknown operator `{$steps[0]}`" : "`{$name}` needs a definition with parts, which `{$steps[0]}` is not", $span);
            }
            $scope->selected[$name] = new DefinedOperator(Selectors::select($name, $entry->definition, array_slice($steps, 1), $span), $entry->scope);
        }
        return $scope->selected[$name];
    }

    /**
     * What identifies a definition across the modules that import it, for a
     * configuration override; 0 for one of an instance with substitutions.
     */
    public static function identity(Entry $entry): int
    {
        if (($entry instanceof DefinedOperator || $entry instanceof DefinedFunction) && $entry->scope->isParametric()) {
            return 0;
        }
        return self::definitionIdentity($entry);
    }

    /** The definition as written in its module, whatever instance it is seen through. */
    public static function definitionIdentity(Entry $entry): int
    {
        return match (true) {
            $entry instanceof DefinedOperator, $entry instanceof DefinedFunction => spl_object_id($entry->definition),
            default => spl_object_id($entry),
        };
    }

    /**
     * Evaluates call arguments: values for ordinary parameters, operators for
     * parameters like `F(_)`.
     *
     * @param list<Expr> $argExprs
     * @param array<string, mixed> $locals
     * @return list<Value|OperatorValue>
     */
    public function evaluateArgs(OperatorValue $callee, array $argExprs, Scope $scope, array $locals): array
    {
        $operatorParams = $this->getOperatorParams($callee);
        $args = [];
        foreach ($argExprs as $index => $argExpr) {
            $args[] = in_array($index, $operatorParams, true)
                ? $this->toOperator($argExpr, $scope, $locals)
                : $this->evaluate($argExpr, $scope, $locals);
        }
        return $args;
    }

    /**
     * The arguments of a call, evaluated when the operator first uses them. A
     * built-in operator gets values.
     *
     * @param list<Expr> $argExprs
     * @param array<string, mixed> $locals
     * @return list<Value|OperatorValue|LetThunk>
     */
    public function makeArguments(OperatorValue $callee, array $argExprs, Scope $scope, array $locals): array
    {
        if ($callee instanceof EntryOperator && $callee->entry instanceof BuiltinOperator) {
            return $this->evaluateArgs($callee, $argExprs, $scope, $locals);
        }
        $operatorParams = $this->getOperatorParams($callee);
        $args = [];
        foreach ($argExprs as $index => $argExpr) {
            $args[] = in_array($index, $operatorParams, true)
                ? $this->toOperator($argExpr, $scope, $locals)
                : $this->makeArgument($argExpr, $scope, $locals);
        }
        return $args;
    }

    /** @param array<string, mixed> $locals */
    private function makeArgument(Expr $expr, Scope $scope, array $locals): Value|LetThunk
    {
        if ($this->coverage !== null) {
            return $this->makeThunk($expr, $scope, $locals);
        }
        if ($expr instanceof OpApply && $expr->args === [] && $expr->prefix === []) {
            $local = $locals[$expr->name] ?? null;
            if ($local instanceof Value || $local instanceof LetThunk) {
                return $local;
            }
        }
        // Without the locals it does not use, the argument is the same at every call.
        return new LetThunk($expr, $scope, array_intersect_key($locals, $this->getNames($expr)) === [] ? [] : $locals);
    }

    /**
     * A definition or an argument to evaluate later. With -coverage it counts where it was written.
     *
     * @param array<string, mixed> $locals
     */
    public function makeThunk(Expr|FunctionDef $body, Scope $scope, array $locals): LetThunk
    {
        return new LetThunk($body, $scope, $locals, $this->coverage?->bind(fn (array $locals) => $this->compiled($body, $scope, $locals)($locals)));
    }

    /** @return list<int> */
    public function getOperatorParams(OperatorValue $callee): array
    {
        $params = match (true) {
            $callee instanceof LambdaOperator => $callee->params,
            $callee instanceof EntryOperator && $callee->entry instanceof DefinedOperator => $callee->entry->definition->params,
            default => null,
        };
        if ($params !== null) {
            $positions = [];
            foreach ($params as $index => $param) {
                if ($param->arity > 0) {
                    $positions[] = $index;
                }
            }
            return $positions;
        }
        if ($callee instanceof EntryOperator && $callee->entry instanceof BuiltinOperator) {
            return $callee->entry->operatorParams;
        }
        return [];
    }

    /**
     * An operator argument: a LAMBDA, or the name of an operator.
     *
     * @param array<string, mixed> $locals
     */
    public function toOperator(Expr $expr, Scope $scope, array $locals): OperatorValue
    {
        if ($expr instanceof Lambda) {
            $params = array_map(fn (string $name) => new OpDecl($name, 0, $expr->span), $expr->params);
            return new LambdaOperator('LAMBDA', $params, $expr->body, $scope, $locals, $this->coverage?->frame);
        }
        if ($expr instanceof OpApply && $expr->args === []) {
            if ($expr->prefix === [] && ($locals[$expr->name] ?? null) instanceof OperatorValue) {
                return $this->coverage === null ? $locals[$expr->name] : $locals[$expr->name]->passedAt($expr->span, $this->coverage);
            }
            [$name, $entry] = $this->resolve($expr, $scope, $locals);
            $operator = new EntryOperator($name, $entry);
            return $this->coverage === null ? $operator : $operator->passedAt($expr->span, $this->coverage);
        }
        throw new TlaEvaluationError('Expected an operator argument', $expr->span);
    }

    /**
     * Whether an expression gives the same value each time that it is evaluated
     * in one state: it has no primes, and calls nothing such as TLCGet or Print.
     *
     * @param array<string, mixed> $locals names bound around it, all to values
     */
    public function isStateFunction(Expr $expr, Scope $scope, array $locals = []): bool
    {
        $constants = array_map(static fn () => Levels::CONSTANT, $locals);
        return ($this->levels ??= new Levels($this))->of($expr, $scope, $constants) <= Levels::STATE
            && ($this->effects ??= new Levels($this, areEffects: true))->of($expr, $scope, $constants) === Levels::CONSTANT;
    }

    /** @param list<Value|OperatorValue|LetThunk> $args */
    public function callEntry(string $name, Entry $entry, array $args, Span $span): Value
    {
        switch ($entry::class) {
            case DefinedOperator::class:
                if ($entry->definition->params === [] && $args === []) {
                    if ($entry->constantValue !== null) {
                        return $entry->constantValue;
                    }
                    if ($this->getLevel($name, $entry) === Levels::CONSTANT) {
                        $state = $this->state;
                        $next = $this->next;
                        $this->setStates(null);
                        $random = $this->randomness->enter(self::describeConstant($name, $entry->scope));
                        $frame = $this->coverage?->frame;
                        if ($this->coverage !== null) {
                            // TLC evaluates constants before it starts to count.
                            $this->coverage->frame = $this->coverage->off;
                        }
                        try {
                            return $entry->constantValue = $this->evaluate($entry->definition->body, $entry->scope);
                        } finally {
                            if ($frame !== null) {
                                $this->coverage->frame = $frame;
                            }
                            $this->randomness->leave($random);
                            $this->setStates($state, $next);
                        }
                    }
                }
                if ($args !== [] && $this->coverage === null && count($entry->results) < self::MAX_RESULTS
                    && $this->isMemoizable($name, $entry)) {
                    return $this->callConstantOperator($name, $entry, $args, $span);
                }
                return $this->callDefinition($name, $entry, $args, $span);
            case BuiltinOperator::class:
                if (count($args) !== $entry->arity) {
                    throw new TlaEvaluationError("`{$name}` takes {$entry->arity} arguments, got " . count($args), $span);
                }
                foreach ($args as $index => $arg) {
                    if ($arg instanceof LetThunk) {
                        $args[$index] = $this->force($arg);
                    }
                }
                try {
                    return ($entry->implementation)($this, $args);
                } catch (TlaEvaluationError $error) {
                    throw $error->withSpan($span);
                }
            case DefinedFunction::class:
                $this->expectNoArgs($name, $args, $span);
                if ($entry->constantValue !== null) {
                    return $entry->constantValue;
                }
                $code = $this->compiled($entry->definition, $entry->scope, []);
                if (($entry->level ??= ($this->levels ??= new Levels($this))->ofEntry($name, $entry)) === Levels::CONSTANT) {
                    $random = $this->randomness->enter(self::describeConstant($name, $entry->scope));
                    try {
                        $evaluate = fn () => $this->inStates(null, null, $code, []);
                        return $entry->constantValue = $this->coverage?->within($this->coverage->off, $evaluate) ?? $evaluate();
                    } finally {
                        $this->randomness->leave($random);
                    }
                }
                if ($this->coverage !== null) {
                    return $this->coverage->call($span, $entry->definition, static fn () => $code([]));
                }
                return $this->functionCache[spl_object_id($entry)] ??= $code([]);
            case DeclaredConstant::class:
                return $this->evaluateConstant($name, $entry, $args, $span);
            case DeclaredVariable::class:
                $this->expectNoArgs($name, $args, $span);
                return $this->evaluateVariable($entry, $span);
            case NamedInstance::class:
                throw new TlaEvaluationError("`{$name}` is an instance; use `{$name}!Op`", $span);
        }
        throw new TlaEvaluationError("Cannot call `{$name}`", $span);
    }

    /**
     * The context of a constant's random choices: a constant is evaluated at
     * its first use, which is not the same in every worker.
     */
    private static function describeConstant(string $name, Scope $scope): string
    {
        $context = "constant {$scope->moduleName}!{$name}";
        foreach ($scope->substitutions as $substitution) {
            foreach ($substitution->locals as $local) {
                if ($local instanceof Value) {
                    $context .= "\x00" . $local->getKey();
                }
            }
        }
        return $context;
    }

    /**
     * Calls a definition with parameters, reusing the result of an earlier call
     * with the same arguments when the body is constant-level and every
     * argument is a value, or an expression that can be evaluated early.
     *
     * @param list<Value|OperatorValue|LetThunk> $args
     */
    private function callConstantOperator(string $name, DefinedOperator $entry, array $args, Span $span): Value
    {
        $key = '';
        foreach ($args as $index => $arg) {
            if ($arg instanceof LetThunk && ($arg->isSimple || $this->hasValue($arg))) {
                try {
                    $args[$index] = $arg = $this->force($arg);
                } catch (TlaEvaluationError) {
                    // It only matters if the body uses the argument.
                }
            }
            if (!$arg instanceof Value) {
                return $this->callDefinition($name, $entry, $args, $span);
            }
            $key .= $arg->getKey() . "\x00";
        }
        if (isset($entry->results[$key])) {
            return $entry->results[$key];
        }
        return $entry->results[$key] = $this->callDefinition($name, $entry, $args, $span);
    }

    /** @param list<Value|OperatorValue|LetThunk> $args */
    private function callDefinition(string $name, DefinedOperator $entry, array $args, Span $span): Value
    {
        $params = $entry->definition->params;
        if (count($params) !== count($args)) {
            throw new TlaEvaluationError("`{$name}` takes " . count($params) . ' arguments, got ' . count($args), $span);
        }
        $locals = [];
        foreach ($params as $index => $param) {
            $locals[$param->name] = $args[$index];
        }
        $code = $entry->code ?? $this->getCode($entry);
        return $this->coverage === null ? $code($locals) : $this->coverage->call($span, $entry->definition->body, static fn () => $code($locals));
    }

    /** @return \Closure(array<string, mixed>): Value the compiled body of a definition, given its parameters */
    public function getCode(DefinedOperator $entry): \Closure
    {
        if ($entry->code === null) {
            $locals = [];
            foreach ($entry->definition->params as $param) {
                $locals[$param->name] = true;
            }
            $entry->code = $this->compiled($entry->definition->body, $entry->scope, $locals);
            $this->compiledEntries[] = $entry;
        }
        return $entry->code;
    }

    /** The level of a definition. */
    public function getLevel(string $name, DefinedOperator $entry): int
    {
        return $entry->level ??= ($this->levels ??= new Levels($this))->ofEntry($name, $entry);
    }

    /** Whether results of calls of a definition with parameters can be remembered. */
    public function isMemoizable(string $name, DefinedOperator $entry): bool
    {
        return $entry->isMemoizable ??= ($this->strictLevels ??= new Levels($this, strict: true))->ofEntry($name, $entry) === Levels::CONSTANT;
    }

    /** Whether an expression without names bound around it has one value, that never changes. */
    public function isConstant(Expr $expr, Scope $scope): bool
    {
        return ($this->strictLevels ??= new Levels($this, strict: true))->of($expr, $scope) === Levels::CONSTANT;
    }

    // What written code calls; see Source\Writer

    /** The value of a name whose meaning is only known now, which is no value yet. */
    public function readLocal(mixed $local, string $name, Span $span): Value
    {
        return match (true) {
            $local instanceof Value => $local,
            $local instanceof LetThunk => $this->force($local),
            $local instanceof OperatorValue => $local->call($this, [], $span),
            default => throw new TlaEvaluationError("`{$name}` is an instance; use `{$name}!Op`", $span),
        };
    }

    /** What a name passed as an argument passes on. */
    public function passLocal(mixed $local, string $name, Span $span): Value|LetThunk
    {
        return $local instanceof LetThunk ? $local : $this->readLocal($local, $name, $span);
    }

    public function failVariable(string $name, Span $span, bool $isNext): never
    {
        throw new TlaEvaluationError(
            !$isNext && $this->state === null
                ? "The variable `{$name}` has no value in a constant expression"
                : "The variable `{$name}` has no value yet",
            $span,
        );
    }

    /**
     * Goes to the next state, for code that evaluates a primed expression.
     *
     * @return array{array<string, Value>|null, array<string, Value>|null, array<int, Value>, int, int} what leaveNext needs
     */
    public function enterNext(): array
    {
        $saved = [$this->state, $this->next, $this->functionCache, $this->stateNumber, $this->nextNumber];
        $this->primes++;
        $this->state = $this->next;
        $this->next = null;
        $this->functionCache = [];
        $this->stateNumber = $this->nextNumber;
        // There is no state after the next one, always the same.
        $this->nextNumber = 0;
        return $saved;
    }

    /** @param array{array<string, Value>|null, array<string, Value>|null, array<int, Value>, int, int} $saved */
    public function leaveNext(array $saved): void
    {
        [$this->state, $this->next, $this->functionCache, $this->stateNumber, $this->nextNumber] = $saved;
        $this->primes--;
    }

    /**
     * @param list<OpDecl> $params
     * @param list<Value|OperatorValue|LetThunk> $args
     * @param array<string, mixed> $locals
     * @param CoverageFrame|null $frame where to count, instead of the frame of this call
     */
    public function evaluateBody(string $name, array $params, array $args, Expr $body, Scope $scope, array $locals, Span $span, ?CoverageFrame $frame = null): Value
    {
        if (count($params) !== count($args)) {
            throw new TlaEvaluationError("`{$name}` takes " . count($params) . ' arguments, got ' . count($args), $span);
        }
        foreach ($params as $index => $param) {
            $locals[$param->name] = $args[$index];
        }
        if ($this->coverage !== null) {
            $evaluate = fn () => $this->evaluate($body, $scope, $locals);
            return $frame === null ? $this->coverage->call($span, $body, $evaluate) : $this->coverage->within($frame, $evaluate);
        }
        return $this->evaluate($body, $scope, $locals);
    }

    /** @param list<Value|OperatorValue|LetThunk> $args */
    private function evaluateConstant(string $name, DeclaredConstant $entry, array $args, Span $span): Value
    {
        $scope = $entry->scope;
        if ($scope->model !== null) {
            $value = $scope->model->getConstant($name, $span);
            if ($value instanceof Value) {
                $this->expectNoArgs($name, $args, $span);
                return $value;
            }
            return $value->call($this, $args, $span);
        }
        $given = $this->scopedConstants[$scope->moduleName][$name] ?? null;
        if ($given !== null) {
            if ($given instanceof Value) {
                $this->expectNoArgs($name, $args, $span);
                return $given;
            }
            return $given->call($this, $args, $span);
        }
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null) {
            if ($entry->arity === 0) {
                return $this->evaluate($substitution->expr, $substitution->scope, $substitution->locals);
            }
            return $this->toOperator($substitution->expr, $substitution->scope, $substitution->locals)->call($this, $args, $span);
        }
        $parentEntry = $scope->parent?->entries[$name] ?? null;
        if ($parentEntry === null) {
            throw new TlaEvaluationError("The constant `{$name}` of module {$scope->moduleName} has no substitution", $span);
        }
        return $this->callEntry($name, $parentEntry, $args, $span);
    }

    public static function independentName(DeclaredVariable $entry): string
    {
        return $entry->name . ' of ' . $entry->scope->moduleName . '#' . spl_object_id($entry->scope);
    }

    private function evaluateVariable(DeclaredVariable $entry, Span $span): Value
    {
        $scope = $entry->scope;
        if ($scope->model !== null) {
            if ($this->state === null) {
                throw new TlaEvaluationError("The variable `{$entry->name}` has no value in a constant expression", $span);
            }
            return $this->state[$entry->name]
                ?? throw new TlaEvaluationError("The variable `{$entry->name}` has no value yet", $span);
        }
        if ($this->independent === $scope) {
            return $this->state[self::independentName($entry)]
                ?? throw new TlaEvaluationError("The variable `{$entry->name}` has no value yet", $span);
        }
        $substitution = $scope->substitutions[$entry->name] ?? null;
        if ($substitution !== null) {
            return $this->evaluate($substitution->expr, $substitution->scope, $substitution->locals);
        }
        $parentEntry = $scope->parent?->entries[$entry->name] ?? null;
        if ($parentEntry === null) {
            throw new TlaEvaluationError("The variable `{$entry->name}` of module {$scope->moduleName} has no substitution", $span);
        }
        return $this->callEntry($entry->name, $parentEntry, [], $span);
    }

    /** @param list<Value|OperatorValue|LetThunk> $args */
    public function getInstanceScope(NamedInstance $instance, array $args): Scope
    {
        if ($instance->cached !== null) {
            return $instance->cached;
        }
        $params = $instance->instance->params;
        $key = $instance->locals === [] ? '' : null;
        foreach ($args as $arg) {
            if ($arg instanceof LetThunk && $arg->locals === []) {
                // The cached scope keeps both objects, and so their ids.
                $key = $key === null ? null : $key . '@' . spl_object_id($arg->body) . ':' . spl_object_id($arg->scope) . "\x00";
                continue;
            }
            $key = $key === null || !$arg instanceof Value ? null : $key . $arg->getKey() . "\x00";
        }
        if ($key !== null && isset($instance->byArguments[$key])) {
            return $instance->byArguments[$key];
        }
        if (count($params) !== count($args)) {
            throw new TlaEvaluationError("The instance `{$instance->instance->name}` takes " . count($params) . ' arguments', $instance->instance->span);
        }
        $locals = $instance->locals;
        foreach ($params as $index => $param) {
            $locals[$param->name] = $args[$index];
        }
        $model = $instance->scope->model ?? $this->findRootModel($instance->scope);
        $scope = $model->getLoader()->instantiate($instance->instance, $instance->scope, $locals);
        if ($params === []) {
            $instance->cached = $scope;
        } elseif ($key !== null && count($instance->byArguments) < self::MAX_RESULTS) {
            $instance->byArguments[$key] = $scope;
        }
        return $scope;
    }

    /**
     * The positions of an instance's parameters that take the place of its
     * module's variables: in `I(v) == INSTANCE M WITH x <- v`, `v'` must be the
     * next value of the argument.
     *
     * @return array<int, true>
     */
    private function getVariableParams(NamedInstance $instance): array
    {
        $this->variableParams ??= new \WeakMap();
        if (isset($this->variableParams[$instance->instance])) {
            return $this->variableParams[$instance->instance];
        }
        $positions = [];
        foreach ($instance->instance->params as $index => $param) {
            $positions[$param->name] = $index;
        }
        $scope = $this->getGenericScope($instance);
        $found = [];
        foreach ($scope->substitutions as $name => $substitution) {
            if (($scope->entries[$name] ?? null) instanceof DeclaredVariable) {
                foreach (array_intersect_key($positions, $this->getNames($substitution->expr)) as $index) {
                    $found[$index] = true;
                }
            }
        }
        return $this->variableParams[$instance->instance] = $found;
    }

    /** The scope of an instance with parameters, for questions that do not depend on their values. */
    private function getGenericScope(NamedInstance $instance): Scope
    {
        if ($instance->instance->params === []) {
            return $this->getInstanceScope($instance, []);
        }
        $this->genericScopes ??= new \WeakMap();
        if (!isset($this->genericScopes[$instance])) {
            $locals = $instance->locals;
            foreach ($instance->instance->params as $param) {
                $locals[$param->name] = BoolValue::of(false);
            }
            $model = $instance->scope->model ?? $this->findRootModel($instance->scope);
            $this->genericScopes[$instance] = $model->getLoader()->instantiate($instance->instance, $instance->scope, $locals);
        }
        return $this->genericScopes[$instance];
    }

    /** What a name refers to, whatever the arguments of the instances in it: `I(x)!Op` with x bound around it. */
    public function resolveGeneric(OpApply $expr, Scope $scope): Entry
    {
        foreach ($expr->prefix as $segment) {
            $instance = $scope->entries[$segment->name] ?? null;
            if ($instance instanceof NamedInstance && $segment->args !== []) {
                $scope = $this->getGenericScope($instance);
                continue;
            }
            if (!$instance instanceof NamedInstance) {
                return $this->resolveEntry($expr, $scope, []);
            }
            $scope = $this->getInstanceScope($instance, []);
        }
        return $this->lookUp($expr, $scope);
    }

    private function findRootModel(Scope $scope): Model
    {
        while ($scope->model === null) {
            $scope = $scope->extender ?? $scope->parent ?? throw new \LogicException('Scope without a root model');
        }
        return $scope->model;
    }

    /** @param list<Value|OperatorValue|LetThunk> $args */
    private function expectNoArgs(string $name, array $args, Span $span): void
    {
        if ($args !== []) {
            throw new TlaEvaluationError("`{$name}` takes no arguments", $span);
        }
    }

    /**
     * The value of a compiled expression in the next state.
     *
     * @param \Closure(array<string, mixed>): Value $code
     * @param array<string, mixed> $locals
     */
    public function evaluatePrimed(\Closure $code, array $locals): Value
    {
        $this->primes++;
        try {
            // There is no state after the next one, always the same.
            return $this->inStates($this->next, null, $code, $locals, [$this->nextNumber, 0]);
        } finally {
            $this->primes--;
        }
    }

    /** @param array<string, mixed> $locals */
    public function isUnchanged(Expr $expr, Scope $scope, array $locals): bool
    {
        if ($this->next === null) {
            throw new TlaEvaluationError('A primed expression can only be evaluated in an action', $expr->span);
        }
        $code = $this->compiled($expr, $scope, $locals);
        try {
            return Values::equals($this->evaluatePrimed($code, $locals), $code($locals));
        } catch (TlaEvaluationError $error) {
            throw $error->withSpan($expr->span);
        }
    }

    // Functions computed on demand

    /**
     * A function whose values are computed when it is applied, in the states
     * it was defined in.
     *
     * @param list<array{int, Bound}> $binders see Compiler::compileBounds
     * @param \Closure(array<string, mixed>): Value $body
     * @param array<string, mixed> $locals
     */
    public function makeLazyFunction(SetValue $domain, array $binders, \Closure $body, array $locals): LazyFunctionValue
    {
        $state = $this->state;
        $next = $this->next;
        $numbers = [$this->stateNumber, $this->nextNumber];
        $body = $this->coverage?->bind($body) ?? $body;
        return new LazyFunctionValue($domain, function (Value $arg) use ($binders, $body, $locals, $state, $next, $numbers): Value {
            $locals = $this->bindArgument($binders, $arg, $locals);
            return $this->state === $state && $this->next === $next
                ? $body($locals)
                : $this->inStates($state, $next, $body, $locals, $numbers);
        });
    }

    /**
     * Binds the argument of a function to the names of its definition.
     *
     * @param list<array{int, Bound}> $binders
     * @param array<string, mixed> $locals
     * @return array<string, mixed>
     */
    public function bindArgument(array $binders, Value $arg, array $locals): array
    {
        if (count($binders) === 1) {
            return $this->bindBound($binders[0][1], $arg, $locals);
        }
        $components = $arg instanceof TupleValue ? $arg->elements : [];
        foreach ($binders as $index => [, $bound]) {
            $locals = $this->bindBound($bound, $components[$index], $locals);
        }
        return $locals;
    }

    // Bounds and LET

    /**
     * Every assignment of the bound names, as locals.
     *
     * @param list<Bound> $bounds
     * @param array<string, mixed> $locals
     * @param int|null $atMost fail rather than give more assignments than this, before the first one
     * @return \Generator<array<string, mixed>>
     */
    public function enumerateBounds(array $bounds, Scope $scope, array $locals, ?int $atMost = null): \Generator
    {
        $slots = [];
        foreach ($bounds as $bound) {
            if ($bound->set === null) {
                throw new TlaEvaluationError('TLC cannot handle the unbounded quantifier over `' . implode(', ', $bound->names) . '`', $bound->span);
            }
            $set = $this->toSet($this->evaluate($bound->set, $scope, $locals), $bound->set);
            if (!$set->isFinite()) {
                throw new TlaEvaluationError('TLC cannot enumerate the infinite set ' . Values::format($set), $bound->set->span);
            }
            if ($bound->isTuple) {
                $slots[] = [$bound, $set];
                continue;
            }
            foreach ($bound->names as $name) {
                $slots[] = [new Bound([$name], false, null, $bound->span), $set];
            }
        }
        if ($atMost !== null) {
            $count = 1;
            foreach ($slots as [, $set]) {
                $count *= $set->size();
                if ($count > $atMost) {
                    throw new TlaEvaluationError("There are more than {$atMost} assignments of the bound names.", $bounds[0]->span);
                }
            }
        }
        yield from $this->enumerateSlots($slots, 0, $locals);
    }

    /**
     * @param list<array{Bound, SetValue}> $slots
     * @param array<string, mixed> $locals
     * @return \Generator<array<string, mixed>>
     */
    private function enumerateSlots(array $slots, int $index, array $locals): \Generator
    {
        if ($index === count($slots)) {
            yield $locals;
            return;
        }
        [$bound, $set] = $slots[$index];
        foreach ($set->iterate() as $element) {
            yield from $this->enumerateSlots($slots, $index + 1, $this->bindBound($bound, $element, $locals));
        }
    }

    /**
     * @param array<string, mixed> $locals
     * @return array<string, mixed>
     */
    public function bindBound(Bound $bound, Value $value, array $locals): array
    {
        if (!$bound->isTuple) {
            $locals[$bound->names[0]] = $value;
            return $locals;
        }
        $value = Values::canonical($value);
        if (!$value instanceof TupleValue || count($value->elements) !== count($bound->names)) {
            throw new TlaEvaluationError('Cannot bind ' . Values::format($value) . ' to <<' . implode(', ', $bound->names) . '>>', $bound->span);
        }
        foreach ($bound->names as $index => $name) {
            $locals[$name] = $value->elements[$index];
        }
        return $locals;
    }

    /**
     * @param list<\TlaPhp\Syntax\Ast\Unit> $definitions
     * @param array<string, mixed> $locals
     * @param bool $isPerUse see LetThunk
     * @return array<string, mixed>
     */
    public function bindLet(array $definitions, Scope $scope, array $locals, bool $isPerUse = false): array
    {
        // A definition sees the ones before it. Recursive ones see themselves:
        // they get the final locals below.
        $recursive = [];
        $names = [];
        foreach ($definitions as $definition) {
            if ($definition instanceof RecursiveDecl) {
                foreach ($definition->operators as $operator) {
                    $names[$operator->name] = true;
                }
                continue;
            }
            if ($definition instanceof OperatorDef) {
                $binding = $definition->params === []
                    ? ($isPerUse ? new LetThunk($definition->body, $scope, $locals, isPerUse: true) : $this->makeThunk($definition->body, $scope, $locals))
                    : new LambdaOperator($definition->name, $definition->params, $definition->body, $scope, $locals);
                $locals[$definition->name] = $binding;
                if ($names !== []) {
                    $recursive[] = $binding;
                }
                continue;
            }
            if ($definition instanceof FunctionDef) {
                $locals[$definition->name] = $recursive[] = $this->makeThunk($definition, $scope, []);
                continue;
            }
            if ($definition instanceof Instance && $definition->name !== null) {
                $locals[$definition->name] = $this->letInstance($definition, $scope, $locals);
                continue;
            }
            throw new TlaUnsupportedError('Only definitions may appear in a LET', $definition->span);
        }
        foreach ($recursive as $binding) {
            $binding->locals = $locals;
        }
        return $locals;
    }

    // Conversions

    /**
     * `LET I == INSTANCE M WITH ...`. Instantiating a module is costly, so the
     * instance is shared between evaluations unless its substitutions use
     * names bound around the LET.
     *
     * @param array<string, mixed> $locals
     */
    private function letInstance(Instance $definition, Scope $scope, array $locals): NamedInstance
    {
        if (array_intersect_key($locals, $this->getNames($definition)) !== []) {
            return new NamedInstance($definition, $scope, $locals);
        }
        $this->letInstances ??= new \WeakMap();
        $byScope = $this->letInstances[$definition] ??= new \WeakMap();
        return $byScope[$scope] ??= new NamedInstance($definition, $scope);
    }

    /**
     * The names and operator symbols used anywhere in a node, bound inside it or not.
     *
     * @return array<string, true>
     */
    public function getNames(object $node): array
    {
        $this->names ??= new \WeakMap();
        if (!isset($this->names[$node])) {
            $names = [];
            self::collectNames($node, $names);
            $this->names[$node] = $names;
        }
        return $this->names[$node];
    }

    /** @param array<string, true> $names */
    private static function collectNames(mixed $node, array &$names): void
    {
        if ($node instanceof At) {
            $names['@'] = true;
        }
        if (is_object($node)) {
            foreach ([$node->name ?? null, $node->operator ?? null] as $name) {
                if (is_string($name)) {
                    $names[$name] = true;
                }
            }
        }
        if (is_object($node) || is_array($node)) {
            foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
                if (is_object($child) || is_array($child)) {
                    self::collectNames($child, $names);
                }
            }
        }
    }

    public function toBool(Value $value, ?Expr $at = null): bool
    {
        if (!$value instanceof BoolValue) {
            throw new TlaEvaluationError('Expected a boolean, got ' . Values::format($value), $at?->span);
        }
        return $value->value;
    }

    public function toSet(Value $value, ?Expr $at = null): SetValue
    {
        if (!$value instanceof SetValue) {
            throw new TlaEvaluationError('Expected a set, got ' . Values::format($value), $at?->span);
        }
        return $value;
    }
}
