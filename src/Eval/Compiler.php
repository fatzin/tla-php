<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaAssertionError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\Source\ActionWriter;
use TlaPhp\Eval\Source\Analysis;
use TlaPhp\Eval\Source\CannotWrite;
use TlaPhp\Eval\Source\Writer;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\At;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoolLiteral;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CartesianProduct;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionSet;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\NumberLiteral;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\RecursiveDecl;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\StringLiteral;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\EnumSetValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\FunctionSetValue;
use TlaPhp\Value\FunctionValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\PowerSetValue;
use TlaPhp\Value\ProductSetValue;
use TlaPhp\Value\RecordSetValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetOperationValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\UnionSetValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Turns an expression into nested PHP closures, once per scope, so that
 * evaluating it again walks no syntax tree. What depends only on where the
 * expression is written is settled here: which node it is, what its names
 * refer to, whether an operator is TLC's own.
 *
 * A compiled expression is a `Closure(array $locals): Value`. The keys of
 * `$locals` are the names bound around the expression, known while compiling
 * (the keys of `$env`); see Evaluator for what they map to. Boolean expressions compile to
 * closures that return a PHP bool, boxed only where a value is needed.
 *
 * An error found while compiling, such as an unknown name, is thrown when the
 * expression is evaluated: TLC does not mind errors it never reaches. Errors
 * carry the position of the innermost expression that failed.
 */
final class Compiler
{
    /** @var \WeakMap<Entry, bool> see isRecursive */
    private \WeakMap $recursive;

    /** Whether make writes PHP; see Evaluator::writeWhenSlow. */
    public bool $isWriting = false;
    private ?Analysis $analysis = null;
    /** How many functions were written. */
    private int $written = 0;
    /** After these many, as for a module instantiated with many values, the time to write them is not earned back. */
    private const int MAX_WRITTEN = 3000;

    public function __construct(private readonly Evaluator $evaluator)
    {
        $this->recursive = new \WeakMap();
    }

    /**
     * The fastest code that is worth making now: closures, or PHP written by Writer.
     *
     * @param array<string, mixed> $env names bound around the expression
     * @return \Closure(array<string, mixed>): Value
     */
    public function make(Expr $expr, Scope $scope, array $env): \Closure
    {
        return $this->isWriting && $this->evaluator->coverage === null && $this->written++ < self::MAX_WRITTEN
            ? $this->getWriter()->write($expr, $scope, $env)
            : $this->compile($expr, $scope, $env);
    }

    /**
     * The same for an expression that must be a boolean.
     *
     * @param array<string, mixed> $env
     * @return \Closure(array<string, mixed>): bool
     */
    public function makeBool(Expr $expr, Scope $scope, array $env): \Closure
    {
        return $this->isWriting && $this->evaluator->coverage === null && $this->written++ < self::MAX_WRITTEN
            ? $this->getWriter()->write($expr, $scope, $env, isBool: true)
            : $this->compileBool($expr, $scope, $env);
    }

    /**
     * An action written as one function; see ActionWriter::writeAction. Null when it is left to StateGenerator.
     *
     * @param array<string, mixed> $locals
     * @return (\Closure(array<string, mixed>, array<string, Value>, \Closure(array<string, Value>): void): void)|null
     */
    public function makeAction(Expr $action, Scope $scope, array $locals, int $variables): ?\Closure
    {
        if (!$this->isWriting || $this->evaluator->coverage !== null || $this->evaluator->independent !== null || $this->written++ >= self::MAX_WRITTEN) {
            return null;
        }
        try {
            return (new ActionWriter($this->evaluator, $this, $this->getAnalysis()))->writeAction($action, $scope, $locals, $variables);
        } catch (CannotWrite) {
            return null;
        }
    }

    private function getAnalysis(): Analysis
    {
        return $this->analysis ??= new Analysis($this->evaluator);
    }

    private function getWriter(): Writer
    {
        return new Writer($this->evaluator, $this, $this->getAnalysis());
    }

    /**
     * @param array<string, mixed> $env names bound around the expression
     * @return \Closure(array<string, mixed>): Value
     */
    public function compile(Expr $expr, Scope $scope, array $env): \Closure
    {
        return $this->counting($expr, $this->compileUncounted($expr, $scope, $env));
    }

    /** With -coverage, code that also counts how often it runs. A literal, \`@\` and what only binds names are not counted, as in TLC. */
    private function counting(Expr $expr, \Closure $code): \Closure
    {
        $coverage = $this->evaluator->coverage;
        return $coverage === null || in_array($expr::class, [NumberLiteral::class, StringLiteral::class, At::class, LetIn::class, Label::class, Lambda::class], true)
            ? $code
            : $coverage->counting($expr, $code);
    }

    /**
     * @param array<string, mixed> $env
     * @return \Closure(array<string, mixed>): Value
     */
    public function compileUncounted(Expr $expr, Scope $scope, array $env): \Closure
    {
        $bool = $this->tryBool($expr, $scope, $env);
        if ($bool !== null) {
            $true = BoolValue::of(true);
            $false = BoolValue::of(false);
            return static fn (array $locals) => $bool($locals) ? $true : $false;
        }
        $evaluator = $this->evaluator;
        $span = $expr->span;
        switch ($expr::class) {
            case OpApply::class:
                return $this->compileName($expr, $scope, $env);
            case NumberLiteral::class:
                if ($expr->isReal) {
                    return self::fail(new TlaUnsupportedError('TLC has no real numbers', $span));
                }
                if (strlen($expr->value) > 10 || (int) $expr->value > IntValue::MAX) {
                    return self::fail(new TlaEvaluationError("The number {$expr->value} is too large: TLC integers are 32-bit", $span));
                }
                return self::always(IntValue::of((int) $expr->value));
            case StringLiteral::class:
                return self::always(new StringValue($expr->value));
            case Binary::class:
                return $this->compileBinary($expr, $scope, $env);
            case Unary::class:
                return $this->compileUnary($expr, $scope, $env);
            case Postfix::class:
                if ($expr->operator !== "'") {
                    return self::fail(new TlaUnsupportedError("TLC does not evaluate `{$expr->operator}`", $span));
                }
                return $this->compilePrimed($expr->operand, $scope, $env);
            case Choose::class:
                return $this->compileChoose($expr, $scope, $env);
            case SetEnum::class:
                $elements = $this->compileAll($expr->elements, $scope, $env);
                return static function (array $locals) use ($elements, $span) {
                    $values = [];
                    foreach ($elements as $element) {
                        $values[] = $element($locals);
                    }
                    try {
                        return Values::makeSet($values);
                    } catch (TlaEvaluationError $error) {
                        throw $error->withSpan($span);
                    }
                };
            case SetFilter::class:
                return $this->compileFilter($expr, $scope, $env);
            case SetMap::class:
                return $this->compileMap($expr, $scope, $env);
            case Tuple::class:
                $elements = $this->compileAll($expr->elements, $scope, $env);
                return static function (array $locals) use ($elements) {
                    $values = [];
                    foreach ($elements as $element) {
                        $values[] = $element($locals);
                    }
                    return new TupleValue($values);
                };
            case CartesianProduct::class:
                $sets = $this->compileSets($expr->sets, $scope, $env);
                return static function (array $locals) use ($sets) {
                    $values = [];
                    foreach ($sets as $set) {
                        $values[] = $set($locals);
                    }
                    return new ProductSetValue($values);
                };
            case FunctionCtor::class:
                return $this->compileFunction($expr, $scope, $env);
            case FunctionApply::class:
                return $this->compileApply($expr, $scope, $env);
            case FunctionSet::class:
                $domain = $this->compileSet($expr->domain, $scope, $env);
                $range = $this->compileSet($expr->range, $scope, $env);
                return static fn (array $locals) => new FunctionSetValue($domain($locals), $range($locals));
            case RecordCtor::class:
                $fields = $this->compileAll($expr->fields, $scope, $env);
                ksort($fields, SORT_STRING);
                return static function (array $locals) use ($fields) {
                    $values = [];
                    foreach ($fields as $name => $field) {
                        $values[$name] = $field($locals);
                    }
                    return new RecordValue($values, isSorted: true);
                };
            case RecordSet::class:
                $fields = $this->compileSets($expr->fields, $scope, $env);
                return static function (array $locals) use ($fields) {
                    $values = [];
                    foreach ($fields as $name => $field) {
                        $values[$name] = $field($locals);
                    }
                    return new RecordSetValue($values);
                };
            case FieldAccess::class:
                return $this->compileField($expr, $scope, $env);
            case Except::class:
                return $this->compileExcept($expr, $scope, $env);
            case At::class:
                return static fn (array $locals) => $locals['@'] ?? throw new TlaEvaluationError('`@` used outside an EXCEPT', $span);
            case IfThenElse::class:
                $condition = $this->compileBool($expr->condition, $scope, $env);
                $then = $this->compile($expr->then, $scope, $env);
                $else = $this->compile($expr->else, $scope, $env);
                return static fn (array $locals) => $condition($locals) ? $then($locals) : $else($locals);
            case CaseExpr::class:
                $arms = [];
                foreach ($expr->arms as $arm) {
                    $arms[] = [$this->compileBool($arm->condition, $scope, $env), $this->compile($arm->value, $scope, $env)];
                }
                $other = $expr->other === null
                    ? self::fail(new TlaEvaluationError('Attempted to evaluate a CASE with no conditions true.', $span))
                    : $this->compile($expr->other, $scope, $env);
                return static function (array $locals) use ($arms, $other) {
                    foreach ($arms as [$condition, $value]) {
                        if ($condition($locals)) {
                            return $value($locals);
                        }
                    }
                    return $other($locals);
                };
            case LetIn::class:
                $inner = $env;
                foreach ($expr->definitions as $definition) {
                    if (isset($definition->name)) {
                        $inner[$definition->name] = true;
                    }
                }
                $body = $this->compile($expr->body, $scope, $inner);
                $definitions = $expr->definitions;
                return static fn (array $locals) => $body($evaluator->bindLet($definitions, $scope, $locals));
            case Label::class:
                return $this->compile($expr->body, $scope, $env);
            case Lambda::class:
                return self::fail(new TlaEvaluationError('A LAMBDA can only be passed as an operator argument', $span));
            case Fairness::class:
            case TemporalQuantified::class:
                return self::fail(new TlaUnsupportedError('A temporal formula has no value in a state: check it as a PROPERTY', $span));
        }
        return self::fail(new TlaUnsupportedError('Cannot evaluate ' . $expr::class, $span));
    }

    /**
     * An expression that must be a boolean.
     *
     * @param array<string, mixed> $env
     * @return \Closure(array<string, mixed>): bool
     */
    public function compileBool(Expr $expr, Scope $scope, array $env): \Closure
    {
        $bool = $this->tryBool($expr, $scope, $env);
        if ($bool !== null) {
            return $this->counting($expr, $bool);
        }
        $code = $this->compile($expr, $scope, $env);
        $evaluator = $this->evaluator;
        $true = BoolValue::of(true);
        return static function (array $locals) use ($code, $evaluator, $true, $expr) {
            $value = $code($locals);
            return $value === $true || $evaluator->toBool($value, $expr);
        };
    }

    /**
     * An expression that must be a set.
     *
     * @param array<string, mixed> $env
     * @return \Closure(array<string, mixed>): SetValue
     */
    public function compileSet(Expr $expr, Scope $scope, array $env): \Closure
    {
        $code = $this->compile($expr, $scope, $env);
        $evaluator = $this->evaluator;
        return static function (array $locals) use ($code, $evaluator, $expr) {
            $value = $code($locals);
            return $value instanceof SetValue ? $value : $evaluator->toSet($value, $expr);
        };
    }

    /**
     * @template K of array-key
     * @param array<K, Expr> $exprs
     * @param array<string, mixed> $env
     * @return array<K, \Closure(array<string, mixed>): Value>
     */
    private function compileAll(array $exprs, Scope $scope, array $env): array
    {
        return array_map(fn (Expr $expr) => $this->compile($expr, $scope, $env), $exprs);
    }

    /**
     * @template K of array-key
     * @param array<K, Expr> $exprs
     * @param array<string, mixed> $env
     * @return array<K, \Closure(array<string, mixed>): SetValue>
     */
    private function compileSets(array $exprs, Scope $scope, array $env): array
    {
        return array_map(fn (Expr $expr) => $this->compileSet($expr, $scope, $env), $exprs);
    }

    private static function always(Value $value): \Closure
    {
        return static fn (array $_locals) => $value;
    }

    private static function fail(TlaError $error): \Closure
    {
        return static fn (array $_locals) => throw $error;
    }

    // Booleans

    /**
     * Code that returns a PHP bool, or null when the expression is not of a
     * form that always gives a boolean.
     *
     * @param array<string, mixed> $env
     * @return (\Closure(array<string, mixed>): bool)|null
     */
    private function tryBool(Expr $expr, Scope $scope, array $env): ?\Closure
    {
        $evaluator = $this->evaluator;
        $span = $expr->span;
        switch ($expr::class) {
            case BoolLiteral::class:
                $value = $expr->value;
                return static fn (array $_locals) => $value;
            case Junction::class:
                $items = [];
                foreach ($expr->items as $item) {
                    $items[] = $this->compileBool($item, $scope, $env);
                }
                return self::junction($expr->operator === '/\\', $items);
            case Binary::class:
                return $this->tryBinaryBool($expr, $scope, $env);
            case Unary::class:
                switch ($expr->operator) {
                    case '~':
                        $operand = $this->compileBool($expr->operand, $scope, $env);
                        return static fn (array $locals) => !$operand($locals);
                    case 'UNCHANGED':
                        return $this->compileUnchanged($expr->operand, $scope, $env, $span);
                    case 'ENABLED':
                        $action = $expr->operand;
                        return static function (array $locals) use ($evaluator, $action, $scope, $span) {
                            if ($evaluator->enabled === null || $evaluator->state === null) {
                                throw new TlaEvaluationError('ENABLED can only be evaluated in a state of the model checker', $span);
                            }
                            return ($evaluator->enabled)($action, $scope, $locals);
                        };
                }
                return null;
            case Quantified::class:
                return $this->compileQuantified($expr, $scope, $env);
            case BoxAction::class:
                $action = $this->compileBool($expr->action, $scope, $env);
                $unchanged = $this->compileUnchanged($expr->subscript, $scope, $env, $span);
                return static fn (array $locals) => $action($locals) || $unchanged($locals);
            case AngleAction::class:
                $action = $this->compileBool($expr->action, $scope, $env);
                $unchanged = $this->compileUnchanged($expr->subscript, $scope, $env, $span);
                return static fn (array $locals) => $action($locals) && !$unchanged($locals);
        }
        return null;
    }

    /** @param list<\Closure(array<string, mixed>): bool> $items */
    private static function junction(bool $isConjunction, array $items): \Closure
    {
        if (count($items) === 2) {
            [$left, $right] = $items;
            return $isConjunction
                ? static fn (array $locals) => $left($locals) && $right($locals)
                : static fn (array $locals) => $left($locals) || $right($locals);
        }
        return static function (array $locals) use ($items, $isConjunction) {
            foreach ($items as $item) {
                if ($item($locals) !== $isConjunction) {
                    return !$isConjunction;
                }
            }
            return $isConjunction;
        };
    }

    /** @param array<string, mixed> $env */
    private function tryBinaryBool(Binary $expr, Scope $scope, array $env): ?\Closure
    {
        $evaluator = $this->evaluator;
        $span = $expr->span;
        switch ($expr->operator) {
            case '/\\':
            case '\/':
                return self::junction($expr->operator === '/\\', [$this->compileBool($expr->left, $scope, $env), $this->compileBool($expr->right, $scope, $env)]);
            case '=>':
                $left = $this->compileBool($expr->left, $scope, $env);
                $right = $this->compileBool($expr->right, $scope, $env);
                return static fn (array $locals) => !$left($locals) || $right($locals);
            case '<=>':
                $left = $this->compileBool($expr->left, $scope, $env);
                $right = $this->compileBool($expr->right, $scope, $env);
                return static fn (array $locals) => $left($locals) === $right($locals);
            case '=':
            case '/=':
                $left = $this->compile($expr->left, $scope, $env);
                $right = $this->compile($expr->right, $scope, $env);
                $wanted = $expr->operator === '=';
                return static function (array $locals) use ($left, $right, $wanted, $span) {
                    try {
                        return Values::equals($left($locals), $right($locals)) === $wanted;
                    } catch (TlaEvaluationError $error) {
                        throw $error->withSpan($span);
                    }
                };
            case '\in':
            case '\notin':
                $element = $this->compile($expr->left, $scope, $env);
                $set = $this->compileSet($expr->right, $scope, $env);
                $wanted = $expr->operator === '\in';
                return static function (array $locals) use ($element, $set, $wanted, $span) {
                    try {
                        $value = $element($locals);
                        return $set($locals)->contains($value) === $wanted;
                    } catch (TlaEvaluationError $error) {
                        throw $error->withSpan($span);
                    }
                };
            case '\subseteq':
                $left = $this->compileSet($expr->left, $scope, $env);
                $right = $this->compileSet($expr->right, $scope, $env);
                return static function (array $locals) use ($left, $right, $span) {
                    try {
                        $elements = $left($locals);
                        $set = $right($locals);
                        foreach ($elements->getElements() as $element) {
                            if (!$set->contains($element)) {
                                return false;
                            }
                        }
                        return true;
                    } catch (TlaEvaluationError $error) {
                        throw $error->withSpan($span);
                    }
                };
            case '<':
            case '>':
            case '<=':
            case '>=':
                $builtin = $this->naturalsOperator($expr->operator, $scope, $env);
                if ($builtin === null) {
                    return null;
                }
                $left = $this->compile($expr->left, $scope, $env);
                $right = $this->compile($expr->right, $scope, $env);
                $wanted = $expr->operator[0] === '<' ? -1 : 1;
                $orEqual = strlen($expr->operator) === 2;
                return static function (array $locals) use ($left, $right, $builtin, $span, $wanted, $orEqual, $evaluator) {
                    $a = $left($locals);
                    $b = $right($locals);
                    if ($a instanceof IntValue && $b instanceof IntValue) {
                        $order = $a->value <=> $b->value;
                        return $order === $wanted || ($orEqual && $order === 0);
                    }
                    return $evaluator->toBool($evaluator->callEntry($builtin->name, $builtin, [$a, $b], $span));
                };
        }
        return null;
    }

    /**
     * Whether an expression is of a form that always gives a boolean, or an error: tryBool compiles it.
     *
     * @param array<string, mixed> $env
     */
    public function isBool(Expr $expr, Scope $scope, array $env): bool
    {
        return match ($expr::class) {
            BoolLiteral::class, Junction::class, Quantified::class, BoxAction::class, AngleAction::class => true,
            Unary::class => in_array($expr->operator, ['~', 'UNCHANGED', 'ENABLED'], true),
            Binary::class => in_array($expr->operator, ['/\\', '\/', '=>', '<=>', '=', '/=', '\in', '\notin', '\subseteq'], true)
                || (in_array($expr->operator, ['<', '>', '<=', '>='], true) && $this->naturalsOperator($expr->operator, $scope, $env) !== null),
            default => false,
        };
    }

    /** The operator of the Naturals module that a symbol names here, or null when it names another. */
    private function naturalsOperator(string $symbol, Scope $scope, array $env): ?BuiltinOperator
    {
        $entry = isset($env[$symbol]) ? null : ($scope->entries[$symbol] ?? null);
        $builtin = StandardModules::get('Naturals')[$symbol] ?? null;
        return $entry === $builtin ? $builtin : null;
    }

    /** @param array<string, mixed> $env */
    private function compileUnchanged(Expr $expr, Scope $scope, array $env, Span $span): \Closure
    {
        $next = $this->compilePrimed($expr, $scope, $env);
        $now = $this->compile($expr, $scope, $env);
        return static function (array $locals) use ($next, $now, $span) {
            try {
                return Values::equals($next($locals), $now($locals));
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    // Names and calls

    /** @param array<string, mixed> $env */
    private function compileName(OpApply $expr, Scope $scope, array $env): \Closure
    {
        $evaluator = $this->evaluator;
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            return $this->compileLocal($expr->name, $expr->args, $scope, $env, $expr->span);
        }
        foreach ($expr->prefix as $index => $segment) {
            if ($segment->args !== [] || ($index === 0 && isset($env[$segment->name]))) {
                // The instance depends on values: find the definition at each evaluation.
                return static function (array $locals) use ($evaluator, $expr, $scope) {
                    [$name, $entry] = $evaluator->resolve($expr, $scope, $locals);
                    return $evaluator->callEntry($name, $entry, $evaluator->makeArguments(new EntryOperator($name, $entry), $expr->args, $scope, $locals), $expr->span);
                };
            }
        }
        try {
            [$name, $entry] = $evaluator->resolve($expr, $scope, []);
        } catch (TlaEvaluationError $error) {
            return self::fail($error->withSpan($expr->span));
        } catch (TlaUnsupportedError $error) {
            return self::fail($error);
        }
        return $this->compileCall($name, $entry, $expr->args, $scope, $env, $expr->span);
    }

    /**
     * A bound variable, a parameter, or a LET definition.
     *
     * @param list<Expr> $args
     * @param array<string, mixed> $env
     */
    private function compileLocal(string $name, array $args, Scope $scope, array $env, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        if ($args === [] && $evaluator->coverage !== null) {
            $code = $this->compileLocalName($name, $span);
            return static function (array $locals) use ($evaluator, $name, $span, $code) {
                $local = $locals[$name];
                return $local instanceof LetThunk && $local->isPerUse
                    ? $evaluator->coverage->call($span, $local->body, static fn () => $evaluator->evaluate($local->body, $local->scope, $local->locals))
                    : $code($locals);
            };
        }
        if ($args === []) {
            return $this->compileLocalName($name, $span);
        }
        $values = $this->compileAll($args, $scope, $env);
        $lazy = array_map(fn (Expr $arg) => $this->compileArgument($arg, $scope, $env), $args);
        return static function (array $locals) use ($evaluator, $name, $args, $values, $lazy, $scope, $span) {
            $local = $locals[$name];
            if (!$local instanceof OperatorValue) {
                throw new TlaEvaluationError($local instanceof LetThunk ? "`{$name}` takes no arguments" : "`{$name}` is a value, not an operator", $span);
            }
            if ($evaluator->getOperatorParams($local) !== []) {
                return $local->call($evaluator, $evaluator->makeArguments($local, $args, $scope, $locals), $span);
            }
            $evaluated = [];
            foreach ($local instanceof EntryOperator && $local->entry instanceof BuiltinOperator ? $values : $lazy as $value) {
                $evaluated[] = $value($locals);
            }
            return $local->call($evaluator, $evaluated, $span);
        };
    }

    private function compileLocalName(string $name, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        return static function (array $locals) use ($evaluator, $name, $span) {
            $local = $locals[$name];
            if ($local instanceof Value) {
                return $local;
            }
            if ($local instanceof LetThunk) {
                return $evaluator->force($local);
            }
            if ($local instanceof OperatorValue) {
                return $local->call($evaluator, [], $span);
            }
            throw new TlaEvaluationError("`{$name}` is an instance; use `{$name}!Op`", $span);
        };
    }

    /**
     * A call of a definition, a built-in operator, a constant or a variable.
     *
     * @param list<Expr> $args
     * @param array<string, mixed> $env
     */
    public function compileCall(string $name, Entry $entry, array $args, Scope $scope, array $env, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        if ($entry instanceof DefinedOperator && count($entry->definition->params) === count($args)) {
            return $args === []
                ? $this->compileDefinition($name, $entry, $span)
                : $this->compileDefinedCall($name, $entry, $args, $scope, $env, $span);
        }
        if ($args === []) {
            switch ($entry::class) {
                case DeclaredVariable::class:
                    return $this->compileVariable($entry, $span);
                case DeclaredConstant::class:
                    return $this->compileConstant($name, $entry, $span);
                case DefinedFunction::class:
                    $id = spl_object_id($entry);
                    return static fn (array $_locals) => $entry->constantValue ?? $evaluator->functionCache[$id] ?? $evaluator->callEntry($name, $entry, [], $span);
                case BuiltinOperator::class:
                    if ($entry->arity === 0 && in_array($name, ['Nat', 'Int', 'BOOLEAN', 'STRING'], true)) {
                        return self::always(($entry->implementation)($evaluator, []));
                    }
            }
        }
        if ($entry instanceof BuiltinOperator && $entry->arity === count($args) && $entry->operatorParams === []) {
            return $this->compileBuiltin($entry, $this->compileAll($args, $scope, $env), $span);
        }
        $operator = new EntryOperator($name, $entry);
        return static fn (array $locals) => $evaluator->callEntry($name, $entry, $evaluator->makeArguments($operator, $args, $scope, $locals), $span);
    }

    /** A definition without parameters: evaluated once when it is constant, as TLC does. */
    private function compileDefinition(string $name, DefinedOperator $entry, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        if ($entry->constantValue !== null) {
            return self::always($entry->constantValue);
        }
        if ($evaluator->coverage !== null) {
            return static fn (array $_locals) => $evaluator->callEntry($name, $entry, [], $span);
        }
        return static function (array $_locals) use ($evaluator, $name, $entry, $span) {
            if ($entry->constantValue !== null) {
                return $entry->constantValue;
            }
            if ($entry->code !== null && $entry->level !== Levels::CONSTANT) {
                if ($evaluator->independent !== null || !($entry->isStateFunction ??= $evaluator->isStateFunction($entry->definition->body, $entry->scope))) {
                    return ($entry->code)([]);
                }
                if ($entry->stateNumber !== $evaluator->stateNumber) {
                    $number = $evaluator->stateNumber;
                    $entry->stateValue = ($entry->code)([]);
                    $entry->stateNumber = $number;
                }
                return $entry->stateValue;
            }
            return $evaluator->callEntry($name, $entry, [], $span);
        };
    }

    /**
     * @param list<Expr> $args
     * @param array<string, mixed> $env
     */
    private function compileDefinedCall(string $name, DefinedOperator $entry, array $args, Scope $scope, array $env, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        $codes = [];
        foreach ($entry->definition->params as $index => $param) {
            $arg = $args[$index];
            $codes[$param->name] = $param->arity > 0
                ? static fn (array $locals) => $evaluator->toOperator($arg, $scope, $locals)
                : $this->compileArgument($arg, $scope, $env);
        }
        return static function (array $locals) use ($evaluator, $name, $entry, $codes, $span) {
            $bound = [];
            foreach ($codes as $param => $code) {
                $bound[$param] = $code($locals);
            }
            // Not known until the first call; false for most operators.
            if ($entry->isMemoizable !== false || $entry->code === null || $evaluator->coverage !== null) {
                return $evaluator->callEntry($name, $entry, array_values($bound), $span);
            }
            return ($entry->code)($bound);
        };
    }

    /**
     * Code that makes the argument of a definition: a literal, what a bound name
     * stands for, or else an expression to evaluate when it is first used.
     *
     * @param array<string, mixed> $env
     * @return \Closure(array<string, mixed>): (Value|LetThunk)
     */
    private function compileArgument(Expr $arg, Scope $scope, array $env): \Closure
    {
        $code = $this->compile($arg, $scope, $env);
        $coverage = $this->evaluator->coverage;
        if ($coverage !== null && !$arg instanceof NumberLiteral && !$arg instanceof StringLiteral) {
            return static fn (array $locals) => new LetThunk($arg, $scope, $locals, $coverage->bind($code));
        }
        if ($arg instanceof NumberLiteral || $arg instanceof StringLiteral || $arg instanceof BoolLiteral) {
            return $code;
        }
        if ($arg instanceof OpApply && $arg->args === [] && $arg->prefix === [] && isset($env[$arg->name])) {
            $name = $arg->name;
            return static function (array $locals) use ($name, $code) {
                $local = $locals[$name];
                return $local instanceof Value || $local instanceof LetThunk ? $local : $code($locals);
            };
        }
        $isSimple = !$this->mayRecurse($arg, $scope, $env);
        $names = $this->evaluator->getNames($arg);
        if (array_intersect_key($env, $names) === [] && array_intersect_key(array_flip(Levels::IMPURE), $names) === []) {
            // The same at every call, so its value in a state is computed once.
            $thunk = new LetThunk($arg, $scope, [], $code, $isSimple);
            return static fn (array $_locals) => $thunk;
        }
        return static fn (array $locals) => new LetThunk($arg, $scope, $locals, $code, $isSimple);
    }

    /**
     * Whether evaluating an expression may call a recursive operator, or one
     * only known at run time.
     *
     * @param array<string, mixed> $env
     */
    public function mayRecurse(mixed $node, Scope $scope, array $env): bool
    {
        if ($node instanceof RecursiveDecl) {
            return true;
        }
        if ($node instanceof OpApply) {
            foreach ($node->prefix as $index => $segment) {
                if ($segment->args !== [] || ($index === 0 && isset($env[$segment->name]))) {
                    return true;
                }
            }
            if ($node->prefix === [] && isset($env[$node->name])) {
                if ($node->args !== []) {
                    return true;
                }
            } else {
                try {
                    if ($this->isRecursive($this->evaluator->resolve($node, $scope, [])[1])) {
                        return true;
                    }
                } catch (TlaEvaluationError|TlaUnsupportedError) {
                    // A name of a LET inside the expression, whose body is walked too, or an error for later.
                }
            }
        } elseif ($node instanceof Binary || $node instanceof Unary) {
            $entry = $scope->entries[$node->operator] ?? null;
            if (isset($env[$node->operator]) || ($entry !== null && $this->isRecursive($entry))) {
                return true;
            }
        }
        foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
            if ((is_array($child) || (is_object($child) && !$child instanceof Span)) && $this->mayRecurse($child, $scope, $env)) {
                return true;
            }
        }
        return false;
    }

    /** Whether a definition calls itself, or another that does. */
    public function isRecursive(Entry $entry): bool
    {
        if (!$entry instanceof DefinedOperator) {
            return false;
        }
        if (!isset($this->recursive[$entry])) {
            // Coming back here while the body is being walked is a cycle.
            $this->recursive[$entry] = true;
            $params = [];
            foreach ($entry->definition->params as $param) {
                if ($param->arity > 0) {
                    $params[$param->name] = true;
                }
            }
            $this->recursive[$entry] = $this->mayRecurse($entry->definition->body, $entry->scope, $params);
        }
        return $this->recursive[$entry];
    }

    /** @param list<\Closure(array<string, mixed>): Value> $args */
    private function compileBuiltin(BuiltinOperator $entry, array $args, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        $implementation = $entry->implementation;
        if (count($args) === 2 && in_array($entry->name, ['+', '-'], true) && $entry === StandardModules::get('Naturals')[$entry->name]) {
            [$left, $right] = $args;
            $sign = $entry->name === '+' ? 1 : -1;
            return static function (array $locals) use ($left, $right, $sign, $implementation, $evaluator, $span) {
                $a = $left($locals);
                $b = $right($locals);
                if ($a instanceof IntValue && $b instanceof IntValue) {
                    $result = $a->value + $sign * $b->value;
                    if ($result >= IntValue::MIN && $result <= IntValue::MAX) {
                        return IntValue::of($result);
                    }
                }
                try {
                    return $implementation($evaluator, [$a, $b]);
                } catch (TlaEvaluationError $error) {
                    throw $error->withSpan($span);
                }
            };
        }
        if ($entry->name === 'AssertError' && count($args) === 2) {
            [$expected, $expr] = $args;
            return static function (array $locals) use ($expected, $expr) {
                try {
                    $expr($locals);
                } catch (TlaEvaluationError|TlaAssertionError $error) {
                    if (!Values::equals($expected($locals), new StringValue($error->getMessage()))) {
                        throw new TlaAssertionError("AssertError expected another error than this one:\n" . $error->getMessage());
                    }
                }
                return BoolValue::of(true);
            };
        }
        return static function (array $locals) use ($args, $implementation, $evaluator, $span) {
            $values = [];
            foreach ($args as $arg) {
                $values[] = $arg($locals);
            }
            try {
                return $implementation($evaluator, $values);
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    private function compileVariable(DeclaredVariable $entry, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        $name = $entry->name;
        if ($entry->scope->model !== null) {
            return static fn (array $_locals) => $evaluator->state[$name] ?? throw new TlaEvaluationError(
                $evaluator->state === null
                    ? "The variable `{$name}` has no value in a constant expression"
                    : "The variable `{$name}` has no value yet",
                $span,
            );
        }
        $scope = $entry->scope;
        $code = $this->compileSubstituted($name, $scope, $span)
            ?? self::fail(new TlaEvaluationError("The variable `{$name}` of module {$scope->moduleName} has no substitution", $span));
        $independentName = Evaluator::independentName($entry);
        return static fn (array $locals) => $evaluator->independent !== $scope
            ? $code($locals)
            : $evaluator->state[$independentName] ?? throw new TlaEvaluationError("The variable `{$name}` has no value yet", $span);
    }

    private function compileConstant(string $name, DeclaredConstant $entry, Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        $scope = $entry->scope;
        if ($scope->model !== null && $entry->arity === 0) {
            $model = $scope->model;
            $value = null;
            // A `<-` constant is evaluated on first use, then kept.
            return static function (array $_locals) use (&$value, $evaluator, $model, $name, $entry, $span) {
                if ($value !== null) {
                    return $value;
                }
                $constant = $model->getConstant($name, $span);
                return $constant instanceof Value ? $value = $constant : $evaluator->callEntry($name, $entry, [], $span);
            };
        }
        $code = $scope->model === null && $entry->arity === 0 && !isset($evaluator->scopedConstants[$scope->moduleName][$name])
            ? $this->compileSubstituted($name, $scope, $span)
            : null;
        return $code ?? static fn (array $_locals) => $evaluator->callEntry($name, $entry, [], $span);
    }

    /** What an instance puts in place of a constant or variable of its module; null when nothing does. */
    private function compileSubstituted(string $name, Scope $scope, Span $span): ?\Closure
    {
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null) {
            if (isset($scope->substituted[$name])) {
                return $scope->substituted[$name];
            }
            $locals = $substitution->locals;
            $code = $this->make($substitution->expr, $substitution->scope, array_fill_keys(array_keys($locals), true));
            $coverage = $this->evaluator->coverage;
            if ($coverage !== null) {
                return static fn (array $_locals) => $coverage->within($coverage->substitutions(), static fn () => $code($locals));
            }
            $evaluator = $this->evaluator;
            $areValues = array_filter($locals, static fn (mixed $local) => !$local instanceof Value) === [];
            if ($substitution->expr instanceof OpApply || !$areValues || !$evaluator->isStateFunction($substitution->expr, $substitution->scope, $locals)) {
                return $scope->substituted[$name] = static fn (array $_locals) => $code($locals);
            }
            // The definitions of the instance name it often in one state.
            [$value, $of] = [null, -1];
            return $scope->substituted[$name] = static function (array $_locals) use (&$value, &$of, $evaluator, $code, $locals) {
                if ($evaluator->independent !== null) {
                    return $code($locals);
                }
                if ($of !== $evaluator->stateNumber) {
                    $number = $evaluator->stateNumber;
                    $value = $code($locals);
                    $of = $number;
                }
                return $value;
            };
        }
        $parent = $scope->parent?->entries[$name] ?? null;
        return $parent === null ? null : $this->compileCall($name, $parent, [], $scope, [], $span);
    }

    /**
     * An operator written as a symbol, such as `+` from Naturals or a user's `++`.
     *
     * @param list<Expr> $operands
     * @param array<string, mixed> $env
     */
    private function compileSymbol(string $symbol, array $operands, Scope $scope, array $env, Span $span): \Closure
    {
        if (isset($env[$symbol])) {
            return $this->compileLocal($symbol, $operands, $scope, $env, $span);
        }
        $entry = $scope->entries[$symbol] ?? null;
        if ($entry === null) {
            $hint = match ($symbol) {
                '+', '-', '*', '^', '<', '>', '<=', '>=', '%', '\div', '..' => ' (EXTENDS Naturals or Integers)',
                '-.' => ' (EXTENDS Integers)',
                '\o' => ' (EXTENDS Sequences)',
                ':>', '@@' => ' (EXTENDS TLC)',
                default => '',
            };
            return self::fail(new TlaEvaluationError("Unknown operator `{$symbol}`{$hint}", $span));
        }
        return $this->compileCall($symbol, $entry, $operands, $scope, $env, $span);
    }

    /** @param array<string, mixed> $env */
    private function compilePrimed(Expr $expr, Scope $scope, array $env): \Closure
    {
        $evaluator = $this->evaluator;
        $span = $expr->span;
        $error = new TlaEvaluationError('A primed expression can only be evaluated in an action', $span);
        if ($expr instanceof OpApply && $expr->args === [] && $expr->prefix === [] && !isset($env[$expr->name]) && $evaluator->coverage === null) {
            $entry = $scope->entries[$expr->name] ?? null;
            if ($entry instanceof DeclaredVariable && $entry->scope->model !== null) {
                $name = $entry->name;
                return static fn (array $_locals) => $evaluator->next[$name]
                    ?? throw ($evaluator->next === null ? $error : new TlaEvaluationError("The variable `{$name}` has no value yet", $span));
            }
        }
        $code = $this->compile($expr, $scope, $env);
        return static function (array $locals) use ($evaluator, $code, $error) {
            if ($evaluator->next === null) {
                throw $error;
            }
            return $evaluator->evaluatePrimed($code, $locals);
        };
    }

    // Operators

    /** @param array<string, mixed> $env */
    private function compileBinary(Binary $expr, Scope $scope, array $env): \Closure
    {
        $span = $expr->span;
        switch ($expr->operator) {
            case '\cup':
            case '\cap':
            case '\\':
                $operator = $expr->operator;
                $left = $this->compileSet($expr->left, $scope, $env);
                $right = $this->compileSet($expr->right, $scope, $env);
                return static function (array $locals) use ($operator, $left, $right, $span) {
                    try {
                        return self::setOperation($operator, $left($locals), $right($locals));
                    } catch (TlaEvaluationError $error) {
                        throw $error->withSpan($span);
                    }
                };
            case '~>':
            case '-+->':
            case '\cdot':
                return self::fail(new TlaUnsupportedError("`{$expr->operator}` has no value in a state: check it as a PROPERTY", $span));
        }
        return $this->compileSymbol($expr->operator, [$expr->left, $expr->right], $scope, $env, $span);
    }

    /** `S \cup T`, `S \cap T` or `S \ T`, kept lazy when a side is infinite. */
    public static function setOperation(string $operator, SetValue $left, SetValue $right): SetValue
    {
        if (!$left->isFinite() || !$right->isFinite()) {
            return new SetOperationValue($operator, $left, $right);
        }
        if ($operator === '\cup') {
            return Values::union($left, $right);
        }
        $leftElements = $left->getElements();
        $isIntersection = $operator === '\cap';
        $elements = [];
        foreach ($leftElements as $element) {
            if ($right->contains($element) === $isIntersection) {
                $elements[] = $element;
            }
        }
        return new EnumSetValue($elements);
    }

    /** @param array<string, mixed> $env */
    private function compileUnary(Unary $expr, Scope $scope, array $env): \Closure
    {
        $span = $expr->span;
        switch ($expr->operator) {
            case 'SUBSET':
                $set = $this->compileSet($expr->operand, $scope, $env);
                return static fn (array $locals) => new PowerSetValue($set($locals));
            case 'UNION':
                // Lazy, as TLC's UnionValue: membership needs no enumeration.
                $sets = $this->compileSet($expr->operand, $scope, $env);
                return static fn (array $locals) => new UnionSetValue($sets($locals));
            case 'DOMAIN':
                $function = $this->compile($expr->operand, $scope, $env);
                return static function (array $locals) use ($function, $span) {
                    $value = $function($locals);
                    if (!$value instanceof FunctionLike) {
                        throw new TlaEvaluationError('Attempted to compute the domain of the non-function ' . Values::format($value), $span);
                    }
                    return $value->getDomain();
                };
            case '[]':
            case '<>':
                return self::fail(new TlaUnsupportedError("`{$expr->operator}` has no value in a state: check it as a PROPERTY", $span));
        }
        return $this->compileSymbol($expr->operator, [$expr->operand], $scope, $env, $span);
    }

    // Bound names

    /**
     * Code for the sets of a list of bounds, and one binder per name or tuple.
     *
     * @param list<Bound> $bounds
     * @param array<string, mixed> $env receives the bound names
     * @return array{list<\Closure(array<string, mixed>): SetValue>, list<array{int, Bound}>} the set of each
     *     bound, and for each binder the position of its set and what it binds
     */
    private function compileBounds(array $bounds, Scope $scope, array &$env, bool $mustEnumerate): array
    {
        $sets = [];
        $binders = [];
        $inner = $env;
        foreach ($bounds as $position => $bound) {
            if ($bound->set === null) {
                $sets[] = self::fail(new TlaEvaluationError('TLC cannot handle the unbounded quantifier over `' . implode(', ', $bound->names) . '`', $bound->span));
            } else {
                $set = $this->compileSet($bound->set, $scope, $env);
                $span = $bound->set->span;
                $sets[] = !$mustEnumerate ? $set : static function (array $locals) use ($set, $span) {
                    $value = $set($locals);
                    if (!$value->isFinite()) {
                        throw new TlaEvaluationError('TLC cannot enumerate the infinite set ' . Values::format($value), $span);
                    }
                    return $value;
                };
            }
            foreach ($bound->isTuple ? [$bound] : array_map(fn (string $name) => new Bound([$name], false, null, $bound->span), $bound->names) as $binder) {
                $binders[] = [$position, $binder];
            }
            foreach ($bound->names as $name) {
                $inner[$name] = true;
            }
        }
        $env = $inner;
        return [$sets, $binders];
    }

    /** @param array<string, mixed> $env */
    private function compileQuantified(Quantified $expr, Scope $scope, array $env): \Closure
    {
        $isForAll = $expr->quantifier === '\A';
        $span = $expr->span;
        [$sets, $binders] = $this->compileBounds($expr->bounds, $scope, $env, true);
        $body = $this->compileBool($expr->body, $scope, $env);
        if (count($binders) === 1 && !$binders[0][1]->isTuple) {
            $set = $sets[0];
            $name = $binders[0][1]->names[0];
            return static function (array $locals) use ($set, $name, $body, $isForAll, $span) {
                try {
                    foreach ($set($locals)->iterate() as $element) {
                        $locals[$name] = $element;
                        if ($body($locals) !== $isForAll) {
                            return !$isForAll;
                        }
                    }
                } catch (TlaEvaluationError $error) {
                    throw $error->withSpan($span);
                }
                return $isForAll;
            };
        }
        $evaluator = $this->evaluator;
        return static function (array $locals) use ($evaluator, $sets, $binders, $body, $isForAll, $span) {
            $values = [];
            foreach ($sets as $set) {
                $values[] = $set($locals);
            }
            try {
                return self::some($evaluator, $values, $binders, 0, $locals, static fn (array $bound) => $body($bound) !== $isForAll) !== $isForAll;
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    /**
     * Runs `visit` on every assignment of the binders, until it returns true.
     *
     * @param list<SetValue> $sets
     * @param list<array{int, Bound}> $binders
     * @param array<string, mixed> $locals
     * @param \Closure(array<string, mixed>): bool $visit
     */
    private static function some(Evaluator $evaluator, array $sets, array $binders, int $index, array $locals, \Closure $visit): bool
    {
        [$position, $bound] = $binders[$index];
        $name = $bound->isTuple ? null : $bound->names[0];
        $isLast = $index === count($binders) - 1;
        foreach ($sets[$position]->iterate() as $element) {
            if ($name !== null) {
                $locals[$name] = $element;
            } else {
                $locals = $evaluator->bindBound($bound, $element, $locals);
            }
            if ($isLast ? $visit($locals) : self::some($evaluator, $sets, $binders, $index + 1, $locals, $visit)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $env */
    private function compileMap(SetMap $expr, Scope $scope, array $env): \Closure
    {
        $evaluator = $this->evaluator;
        $span = $expr->span;
        [$sets, $binders] = $this->compileBounds($expr->bounds, $scope, $env, true);
        $element = $this->compile($expr->element, $scope, $env);
        return static function (array $locals) use ($evaluator, $sets, $binders, $element, $span) {
            $values = [];
            foreach ($sets as $set) {
                $values[] = $set($locals);
            }
            $elements = [];
            try {
                self::some($evaluator, $values, $binders, 0, $locals, static function (array $bound) use (&$elements, $element) {
                    $elements[] = $element($bound);
                    return false;
                });
                return Values::makeSet($elements);
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    /** @param array<string, mixed> $env */
    private function compileChoose(Choose $expr, Scope $scope, array $env): \Closure
    {
        $evaluator = $this->evaluator;
        $bound = $expr->bound;
        $span = $expr->span;
        [$sets, $binders] = $this->compileBounds([$bound], $scope, $env, true);
        $body = $this->compileBool($expr->body, $scope, $env);
        $set = $sets[0];
        return static function (array $locals) use ($evaluator, $bound, $set, $binders, $body, $span) {
            $values = [$set($locals)];
            $found = null;
            try {
                self::some($evaluator, $values, $binders, 0, $locals, static function (array $inner) use (&$found, $body, $bound) {
                    if (!$body($inner)) {
                        return false;
                    }
                    $found = $bound->isTuple
                        ? new TupleValue(array_map(static fn (string $name) => $inner[$name], $bound->names))
                        : $inner[$bound->names[0]];
                    return true;
                });
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
            return $found ?? throw new TlaEvaluationError('Attempted to compute the value of an expression of the form CHOOSE x \in S: P, but no element of S satisfied P.', $span);
        };
    }

    /** @param array<string, mixed> $env */
    private function compileFilter(SetFilter $expr, Scope $scope, array $env): \Closure
    {
        $evaluator = $this->evaluator;
        $bound = $expr->bound;
        $span = $expr->span;
        [$sets] = $this->compileBounds([$bound], $scope, $env, false);
        $set = $sets[0];
        $predicate = $this->compileBool($expr->predicate, $scope, $env);
        $name = $bound->isTuple ? null : $bound->names[0];
        return static function (array $locals) use ($evaluator, $bound, $name, $set, $predicate, $span) {
            $base = $set($locals);
            if (!$base->isFinite()) {
                $test = static fn (Value $element) => $predicate($evaluator->bindBound($bound, $element, $locals));
                return new FilteredSetValue($base, $evaluator->coverage?->bind($test) ?? $test);
            }
            $elements = [];
            try {
                foreach ($base->iterate() as $element) {
                    if ($name !== null) {
                        $locals[$name] = $element;
                    } else {
                        $locals = $evaluator->bindBound($bound, $element, $locals);
                    }
                    if ($predicate($locals)) {
                        $elements[] = $element;
                    }
                }
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
            return new EnumSetValue($elements);
        };
    }

    // Functions

    /**
     * @param array<string, mixed> $env
     * @param bool $isLazy whether to compute values only when the function is applied
     */
    private function compileFunction(FunctionCtor $expr, Scope $scope, array $env, bool $isLazy = false): \Closure
    {
        $evaluator = $this->evaluator;
        $span = $expr->span;
        [$sets, $binders] = $this->compileBounds($expr->bounds, $scope, $env, false);
        $body = $this->compile($expr->body, $scope, $env);
        $name = count($binders) === 1 && !$binders[0][1]->isTuple ? $binders[0][1]->names[0] : null;
        return static function (array $locals) use ($evaluator, $sets, $binders, $body, $name, $span, $isLazy) {
            $domains = [];
            foreach ($sets as $set) {
                $domains[] = $set($locals);
            }
            try {
                $domain = self::domain($domains, $binders);
                if ($isLazy || !$domain->isFinite()) {
                    return $evaluator->makeLazyFunction($domain, $binders, $body, $locals);
                }
                $elements = $domain->getElements();
                $values = [];
                foreach ($elements as $element) {
                    if ($name !== null) {
                        $locals[$name] = $element;
                    } else {
                        $locals = $evaluator->bindArgument($binders, $element, $locals);
                    }
                    $values[] = $body($locals);
                }
                return Values::makeFunction($elements, $values, isSorted: true);
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    /**
     * The domain of a function with the given binders.
     *
     * @param list<SetValue> $sets
     * @param list<array{int, Bound}> $binders
     */
    private static function domain(array $sets, array $binders): SetValue
    {
        if (count($binders) === 1) {
            return $sets[0];
        }
        $domains = [];
        foreach ($binders as [$position]) {
            $domains[] = $sets[$position];
        }
        return new ProductSetValue($domains);
    }

    /**
     * `f[x \in S] == e`: a function computed on demand, whose body may apply it.
     *
     * @param list<Bound> $bounds
     * @param array<string, mixed> $env
     * @return \Closure(array<string, mixed>): LazyFunctionValue
     */
    public function compileRecursiveFunction(array $bounds, Expr $body, Scope $scope, array $env): \Closure
    {
        $evaluator = $this->evaluator;
        [$sets, $binders] = $this->compileBounds($bounds, $scope, $env, false);
        $code = $this->make($body, $scope, $env);
        return static function (array $locals) use ($evaluator, $sets, $binders, $code) {
            $domains = [];
            foreach ($sets as $set) {
                $domains[] = $set($locals);
            }
            return $evaluator->makeLazyFunction(self::domain($domains, $binders), $binders, $code, $locals);
        };
    }

    /** @param array<string, mixed> $env */
    private function compileApply(FunctionApply $expr, Scope $scope, array $env): \Closure
    {
        $span = $expr->span;
        $function = $expr->function instanceof FunctionCtor && $this->evaluator->coverage !== null
            // So that the values it does not need are not counted, as TLC does not compute them.
            ? $this->counting($expr->function, $this->compileFunction($expr->function, $scope, $env, true))
            : $this->compile($expr->function, $scope, $env);
        $arg = count($expr->args) === 1
            ? $this->compile($expr->args[0], $scope, $env)
            : $this->compile(new Tuple($expr->args, $span), $scope, $env);
        return static function (array $locals) use ($function, $arg, $span) {
            $applied = $function($locals);
            $value = $arg($locals);
            if (!$applied instanceof FunctionLike) {
                throw new TlaEvaluationError('Attempted to apply the non-function ' . Values::format($applied) . ' to an argument', $span);
            }
            try {
                return $applied->apply($value) ?? throw new TlaEvaluationError(
                    'Attempted to apply function: ' . Values::format($applied) . "\nto argument " . Values::format($value)
                    . ', which is not in the domain of the function.',
                    $span,
                );
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    /** @param array<string, mixed> $env */
    private function compileField(FieldAccess $expr, Scope $scope, array $env): \Closure
    {
        $span = $expr->span;
        $field = $expr->field;
        $key = new StringValue($field);
        $record = $this->compile($expr->record, $scope, $env);
        return static function (array $locals) use ($record, $field, $key, $span) {
            $value = $record($locals);
            if ($value instanceof RecordValue && isset($value->fields[$field])) {
                return $value->fields[$field];
            }
            if (!$value instanceof FunctionLike) {
                throw new TlaEvaluationError("Attempted to access field `{$field}` of the non-record " . Values::format($value), $span);
            }
            try {
                return $value->apply($key)
                    ?? throw new TlaEvaluationError("Attempted to access nonexistent field `{$field}` of record " . Values::format($value), $span);
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
        };
    }

    /** @param array<string, mixed> $env */
    private function compileExcept(Except $expr, Scope $scope, array $env): \Closure
    {
        $span = $expr->span;
        $function = $this->compile($expr->function, $scope, $env);
        $updates = [];
        foreach ($expr->updates as $update) {
            $path = [];
            foreach ($update->path as $step) {
                $path[] = match (true) {
                    is_string($step) => self::always(new StringValue($step)),
                    count($step) === 1 => $this->compile($step[0], $scope, $env),
                    default => $this->compile(new Tuple($step, self::spanOfStep($update->span, count($path))), $scope, $env),
                };
            }
            $updates[] = [$path, $this->compile($update->value, $scope, [...$env, '@' => true]), $update->value->span];
        }
        $onMissing = $this->missingIndex($span);
        return static function (array $locals) use ($function, $updates, $span, $onMissing) {
            $value = $function($locals);
            try {
                foreach ($updates as [$path, $code, $valueSpan]) {
                    $value = self::update($value, $path, 0, $code, $valueSpan, $locals, $onMissing);
                }
            } catch (TlaEvaluationError $error) {
                throw $error->withSpan($span);
            }
            return $value;
        };
    }

    /** Warns about an EXCEPT that changes nothing. */
    public function missingIndex(Span $span): \Closure
    {
        $evaluator = $this->evaluator;
        return static function (FunctionLike $function, Value $arg) use ($evaluator, $span): void {
            self::checkIndex($function, $arg);
            // Almost always a misspelled field or a wrong index. Once for each place is enough.
            if (!isset($evaluator->warned["{$span}"])) {
                $evaluator->warned["{$span}"] = true;
                ($evaluator->output)("Warning: {$span}: this EXCEPT changes nothing, because " . Values::format($arg)
                    . ' is not in the domain of ' . Values::format($function));
            }
        };
    }

    /** A place for the tuple that \`![a, b]\` stands for, another for each step of the path. */
    public static function spanOfStep(Span $bang, int $position): Span
    {
        return new Span($bang->file, $bang->line, $bang->column + $position);
    }

    /**
     * @param list<\Closure(array<string, mixed>): Value> $path
     * @param \Closure(array<string, mixed>): Value $code the new value, with `@` bound to the old one
     * @param array<string, mixed> $locals
     * @param \Closure(FunctionLike, Value): void $onMissing
     */
    private static function update(Value $function, array $path, int $depth, \Closure $code, Span $span, array $locals, \Closure $onMissing): Value
    {
        if (!$function instanceof FunctionLike) {
            throw new TlaEvaluationError('Attempted to apply EXCEPT to the non-function ' . Values::format($function), $span);
        }
        $arg = $path[$depth]($locals);
        $old = $function->apply($arg);
        if ($old === null) {
            $onMissing($function, $arg);
            return $function;
        }
        if ($depth === count($path) - 1) {
            $locals['@'] = $old;
            $new = $code($locals);
        } else {
            $new = self::update($old, $path, $depth + 1, $code, $span, $locals, $onMissing);
        }
        return self::replace($function, $arg, $new);
    }

    /** The function with another value for an argument in its domain. */
    public static function replace(FunctionLike $function, Value $arg, Value $new): Value
    {
        if ($function instanceof TupleValue && $arg instanceof IntValue) {
            $elements = $function->elements;
            $elements[$arg->value - 1] = $new;
            return new TupleValue($elements);
        }
        if ($function instanceof RecordValue && $arg instanceof StringValue) {
            return $function->with($arg->value, $new);
        }
        if ($function instanceof FunctionValue) {
            return $function->with($arg, $new);
        }
        [$domain, $values] = $function->getPairs();
        $key = $arg->getKey();
        foreach ($domain as $index => $element) {
            if ($element->getKey() === $key) {
                $values[$index] = $new;
            }
        }
        return Values::makeFunction($domain, $values);
    }

    /** An index that cannot be compared with those of the function is an error, as when the function is applied. */
    private static function checkIndex(FunctionLike $function, Value $arg): void
    {
        $isWrong = match (true) {
            $function instanceof TupleValue => !$arg instanceof IntValue,
            // TLC accepts a model value where the record was written as a function.
            $function instanceof RecordValue => !$arg instanceof StringValue && !$arg instanceof ModelValue,
            default => false,
        };
        if ($isWrong) {
            throw new TlaEvaluationError('Attempted to change ' . Values::format($function) . ' at the index ' . Values::format($arg)
                . ($function instanceof TupleValue ? ', which is not an integer' : ', which is not a string'));
        }
        $function->getDomain()->contains($arg);
    }
}
