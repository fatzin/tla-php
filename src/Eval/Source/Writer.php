<?php

declare(strict_types=1);

namespace TlaPhp\Eval\Source;

use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\BuiltinOperator;
use TlaPhp\Eval\Compiler;
use TlaPhp\Eval\DeclaredConstant;
use TlaPhp\Eval\DeclaredVariable;
use TlaPhp\Eval\DefinedFunction;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\Entry;
use TlaPhp\Eval\EntryOperator;
use TlaPhp\Eval\Evaluator;
use TlaPhp\Eval\LetThunk;
use TlaPhp\Eval\Levels;
use TlaPhp\Eval\Scope;
use TlaPhp\Eval\StandardModules;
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
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\StringLiteral;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\EnumSetValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\FunctionSetValue;
use TlaPhp\Value\FunctionValue;
use TlaPhp\Value\InfiniteSetValue;
use TlaPhp\Value\IntervalValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\PowerSetValue;
use TlaPhp\Value\ProductSetValue;
use TlaPhp\Value\RecordSetValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\UnionSetValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Writes an expression as the text of one PHP function, where Compiler makes a
 * closure for each of its parts. It gives the same values and the same errors,
 * several times faster: names are PHP variables, integers stay PHP integers,
 * and calls of definitions are replaced by their bodies.
 *
 * It is used for what is evaluated often, after a while; see Compiler::write.
 * What it does not know how to write, it leaves to a closure of Compiler, so
 * Compiler says what an expression means, and this class must agree with it.
 *
 * What the text may hold. Nothing of a specification is copied to it, but the
 * names of variables, bound names and record fields that are made of letters,
 * digits and `_`, always between quotes (see key). Any other text, value, name
 * or position is an element of the array of constants, `$c`, given to the
 * function when it is made. Numbers are written from PHP integers.
 *
 * In the function, `$e` is the Evaluator, `$l` holds the locals, `$s` and `$n`
 * are the current and the next state, and `$p` is the position in `$c` of the
 * place to give to an error that has none, as the `try` around each closure of
 * Compiler does. Variables made here have a letter and a number, and each is
 * assigned in one place.
 */
class Writer
{
    /** The most expressions written in one function; the rest is written in others. */
    protected const int MAX_NODES = 1500;
    /** The largest body that is written in place of a call. */
    private const int MAX_BODY = 160;
    /** The most expressions written for all the uses of a name that stands for one, after the first. */
    protected const int MAX_REPEATED = 24;
    private const int MAX_DEPTH = 40;
    /** The largest set that is enumerated while writing. */
    private const int MAX_ELEMENTS = 1024;

    protected string $code = '';
    /** @var list<mixed> */
    protected array $constants = [];
    /** @var array<string, int> */
    private array $positions = [];
    protected int $counter = 0;
    protected int $nodes = 0;
    private int $depth = 0;
    /** Where an error without a place happened, for the code being written. */
    protected ?Span $span = null;
    private bool $hasPlaces = false;
    /** Whether the code being written is evaluated in the next state. */
    protected bool $isNext = false;
    /** Whether that code hands over to other code, which reads the states of the evaluator. */
    protected bool $isOutward = false;
    /** Whether the code is only right while no instance has variables of its own; see Evaluator::$independent. */
    protected bool $dependsOnInstances = false;
    /** @var array<string, Piece> what was already read, by name, in code that always runs before what is being written */
    protected array $read = [];
    /** @var array<int, Piece> by the id of a Local, what the variable that keeps its value holds */
    protected array $kept = [];
    /** @var array<int, Local> those of the values kept */
    protected array $locals = [];
    /** @var array<int, int> by the id of a Local, how many expressions were written for it */
    protected array $repeated = [];
    /** @var array<int, array<string, true>> by the id of a Local, the variables to unset where it is bound */
    private array $resets = [];

    public function __construct(protected readonly Evaluator $evaluator, protected readonly Compiler $compiler, protected readonly Analysis $analysis)
    {
        $this->constants = [BoolValue::of(true), BoolValue::of(false)];
    }

    /**
     * @param array<string, mixed> $names bound around the expression
     * @param bool $isBool whether the function returns a PHP bool, and refuses anything else
     * @return \Closure(array<string, mixed>): (Value|bool)
     */
    public function write(Expr $expr, Scope $scope, array $names, bool $isBool = false): \Closure
    {
        $env = [];
        foreach ($names as $name => $_) {
            $env[$name] = Local::slot('$l[' . $this->key((string) $name) . ']');
        }
        $result = $isBool ? $this->bool($expr, $scope, $env) : $this->box($this->value($expr, $scope, $env));
        $this->emit("return {$result};");
        $compiler = $this->compiler;
        $code = null;
        return $this->load('array $l', '$l', static function (array $locals) use (&$code, $compiler, $expr, $scope, $names, $isBool) {
            $code ??= $isBool ? $compiler->compileBool($expr, $scope, $names) : $compiler->compile($expr, $scope, $names);
            return $code($locals);
        });
    }

    /**
     * @param string $params of the function, as PHP
     * @param string $args the same, for a call
     * @param \Closure|null $otherwise what to call where the code cannot be used
     */
    protected function load(string $params, string $args, ?\Closure $otherwise = null): \Closure
    {
        $code = preg_replace_callback('~/\*:(\d+):\*/~', fn (array $match) => implode(' ', array_map(
            static fn (string $variable) => "{$variable} = null;",
            array_keys($this->resets[(int) $match[1]] ?? []),
        )), $this->code);
        if ($this->hasPlaces) {
            $code = "\$p = null;\ntry {\n{$code}} catch (TlaEvaluationError \$x) {\nthrow \$p === null ? \$x : \$x->withSpan(\$c[\$p]);\n}\n";
        }
        $code = $this->prologue() . $code;
        if ($this->dependsOnInstances && $otherwise !== null) {
            $code = "if (\$e->independent !== null) {\nreturn {$this->constant($otherwise)}({$args});\n}\n{$code}";
        }
        $uses = '';
        foreach ([
            TlaError::class, TlaEvaluationError::class, EntryOperator::class, LetThunk::class, \TlaPhp\Eval\LambdaOperator::class, Compiler::class, Runtime::class,
            EnumSetValue::class, FunctionLike::class, FunctionSetValue::class, FunctionValue::class, IntervalValue::class, IntValue::class, ModelValue::class,
            PowerSetValue::class, ProductSetValue::class, RecordSetValue::class, RecordValue::class, SetValue::class, StringValue::class, TupleValue::class,
            UnionSetValue::class, Value::class, Values::class,
        ] as $class) {
            $uses .= "use {$class};\n";
        }
        $make = Loader::load("namespace TlaPhp\\Eval\\Source\\Written;\n{$uses}return static function (\$e, array \$c): \\Closure {\n"
            . "return static function ({$params}) use (\$e, \$c) {\n{$code}};\n};\n");
        return $make($this->evaluator, $this->constants);
    }

    /** PHP for the start of the function. */
    protected function prologue(): string
    {
        return "\$s = \$e->state;\n\$n = \$e->next;\n";
    }

    // Text

    protected function emit(string $line): void
    {
        $this->code .= $line . "\n";
    }

    protected function variable(string $letter): string
    {
        return '$' . $letter . ++$this->counter;
    }

    /** PHP for something that the text cannot hold. */
    protected function constant(mixed $value): string
    {
        if ($value === BoolValue::of(true)) {
            return '$c[0]';
        }
        if ($value === BoolValue::of(false)) {
            return '$c[1]';
        }
        // The array keeps the objects, so no other gets the id of one of them.
        $key = is_object($value) ? 'o' . spl_object_id($value) : (is_string($value) ? "s{$value}" : null);
        if ($key !== null && isset($this->positions[$key])) {
            return "\$c[{$this->positions[$key]}]";
        }
        $this->constants[] = $value;
        $position = count($this->constants) - 1;
        if ($key !== null) {
            $this->positions[$key] = $position;
        }
        return "\$c[{$position}]";
    }

    /** PHP for a string that is the key of an array. */
    protected function key(string $name): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1 ? "'{$name}'" : $this->constant($name);
    }

    /** Assigns an expression to a variable when it cannot be written twice. */
    protected function hold(Piece $piece): Piece
    {
        if ($piece->isPlain() && ($piece->kind !== Piece::RANGE || Piece::int($piece->high)->isPlain())) {
            return $piece;
        }
        $variable = $this->variable('t');
        $this->emit("{$variable} = {$piece->code};");
        if ($piece->kind === Piece::RANGE) {
            $high = $this->variable('t');
            $this->emit("{$high} = {$piece->high};");
            return Piece::range($variable, $high, $piece->constant);
        }
        return match ($piece->kind) {
            Piece::INT => Piece::int($variable, $piece->constant),
            Piece::BOOL => Piece::bool($variable, $piece->constant),
            default => Piece::value($variable, $piece->class, $piece->constant),
        };
    }

    /** PHP for the Value. */
    protected function box(Piece $piece): string
    {
        if ($piece->constant !== null) {
            return $this->constant($piece->constant);
        }
        return match ($piece->kind) {
            Piece::INT => "IntValue::of({$piece->code})",
            Piece::BOOL => "({$piece->code} ? \$c[0] : \$c[1])",
            Piece::RANGE => "new IntervalValue({$piece->code}, {$piece->high})",
            default => $piece->code,
        };
    }

    /** PHP for the int in a value, and a test that it is one, or null when it is known to be. */
    private static function int(Piece $piece): ?string
    {
        return match (true) {
            $piece->kind === Piece::INT => $piece->code,
            $piece->kind === Piece::VALUE && ($piece->class === null || $piece->class === IntValue::class) => "{$piece->code}->value",
            default => null,
        };
    }

    private static function intTest(Piece $piece): string
    {
        return $piece->kind === Piece::VALUE && $piece->class === null ? "{$piece->code} instanceof IntValue" : '';
    }

    /**
     * Says where the next error without a place happened: at the span, or else
     * in the expression being written.
     */
    protected function mark(?Span $span = null): void
    {
        $span ??= $this->span;
        $this->hasPlaces = $this->hasPlaces || $span !== null;
        $this->emit('$p = ' . ($span === null ? 'null' : substr($this->constant($span), 3, -1)) . ';');
    }

    /**
     * Writes code whose errors get this place.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    protected function at(Span $span, \Closure $write): mixed
    {
        $saved = $this->span;
        $this->span = $span;
        try {
            return $write();
        } finally {
            $this->span = $saved;
        }
    }

    /**
     * Writes code apart.
     *
     * @template T
     * @param \Closure(): T $write
     * @return array{string, T}
     */
    protected function capture(\Closure $write): array
    {
        $saved = $this->code;
        $this->code = '';
        try {
            $result = $write();
            return [$this->code, $result];
        } finally {
            $this->code = $saved;
        }
    }

    /**
     * Writes code that may not run: what it reads is not known after it.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    protected function maybe(\Closure $write): mixed
    {
        $saved = $this->read;
        try {
            return $write();
        } finally {
            $this->read = $saved;
        }
    }

    // What is left to others

    /**
     * An expression left to a closure of Compiler.
     *
     * @param array<string, Local> $env
     */
    private function leave(Expr $expr, Scope $scope, array $env): Piece
    {
        $names = array_intersect_key($env, $this->evaluator->getNames($expr));
        $compiler = $this->compiler;
        $code = null;
        // Much of what is left is never evaluated, such as what to do with infinite sets.
        $closure = static function (array $locals) use (&$code, $compiler, $expr, $scope, $names) {
            $code ??= $compiler->compileUncounted($expr, $scope, $names);
            return $code($locals);
        };
        return $this->call($this->constant($closure) . '(' . $this->locals($names) . ')');
    }

    /**
     * An expression written in a function of its own.
     *
     * @param array<string, Local> $env
     */
    protected function apart(Expr $expr, Scope $scope, array $env): Piece
    {
        $names = array_intersect_key($env, $this->evaluator->getNames($expr));
        $evaluator = $this->evaluator;
        return $this->call($this->constant(static fn (array $locals) => $evaluator->evaluate($expr, $scope, $locals)) . '(' . $this->locals($names) . ')');
    }

    /** Says that the code after it hands over to other code, which reads the states of the evaluator. */
    protected function goOutward(): void
    {
        $this->isOutward = true;
    }

    /** The result of PHP that evaluates something else, which may fail. */
    protected function call(string $code, ?Span $span = null): Piece
    {
        $this->goOutward();
        $this->mark($span);
        $variable = $this->variable('t');
        $this->emit("{$variable} = {$code};");
        return Piece::value($variable);
    }

    /**
     * PHP for the locals of other code.
     *
     * @param array<string, Local> $env
     */
    protected function locals(array $env): string
    {
        $isSame = true;
        foreach ($env as $name => $local) {
            $isSame = $isSame && $local->slot === '$l[' . $this->key((string) $name) . ']';
        }
        if ($isSame) {
            return $env === [] ? '[]' : '$l';
        }
        $items = [];
        foreach ($env as $name => $local) {
            $items[] = $this->key((string) $name) . ' => ' . $this->give($local);
        }
        return '[' . implode(', ', $items) . ']';
    }

    /** PHP for what other code finds under a name: a value, a LetThunk or an operator. */
    protected function give(Local $local): string
    {
        if ($local->piece !== null) {
            return $this->box($local->piece);
        }
        if ($local->slot !== null) {
            return $local->slot;
        }
        if ($local->entry !== null) {
            return $this->constant(new EntryOperator($local->name, $local->entry));
        }
        $names = array_intersect_key($local->env, $this->evaluator->getNames($local->expr));
        $variable = "\$o{$local->id}";
        if ($local->params === null) {
            $isSimple = !$this->compiler->mayRecurse($local->expr, $local->scope, $local->env);
            if ($names === [] && !$this->analysis->hasEffects($local->scope)) {
                // The same at every call, so its value in a state is computed once.
                return $this->constant(new LetThunk($local->expr, $local->scope, [], isSimple: $isSimple));
            }
            $code = "new LetThunk({$this->constant($local->expr)}, {$this->constant($local->scope)}, {$this->locals($names)}, null, " . ($isSimple ? 'true' : 'false') . ')';
        } else {
            $code = "new LambdaOperator({$this->constant($local->name)}, {$this->constant($local->params)}, {$this->constant($local->expr)}, {$this->constant($local->scope)}, {$this->locals($names)})";
        }
        // One for all that get it, so that it is evaluated once.
        $this->resets[$local->id][$variable] = true;
        return "({$variable} ??= {$code})";
    }

    // Names

    /**
     * What an argument or a definition of a LET gives to a name.
     *
     * @param array<string, Local> $env
     */
    protected function bind(Expr $expr, Scope $scope, array $env): Local
    {
        if ($expr instanceof OpApply && $expr->args === [] && $expr->prefix === [] && isset($env[$expr->name])
            && $env[$expr->name]->entry === null && $env[$expr->name]->params === null) {
            return $env[$expr->name];
        }
        $id = ++$this->counter;
        $this->emit("/*:{$id}:*/");
        return Local::expression($expr, $scope, $env, $this->isNext, $id);
    }

    /**
     * What an operator argument gives to a parameter; null when it is only known at run time.
     *
     * @param array<string, Local> $env
     */
    protected function bindOperator(Expr $expr, Scope $scope, array $env): ?Local
    {
        if ($expr instanceof Lambda) {
            $id = ++$this->counter;
            $this->emit("/*:{$id}:*/");
            return Local::operator('LAMBDA', array_map(static fn (string $name) => new OpDecl($name, 0, $expr->span), $expr->params), $expr->body, $scope, $env, $id);
        }
        if (!$expr instanceof OpApply || $expr->args !== []) {
            return null;
        }
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            $local = $env[$expr->name];
            return $local->entry !== null || $local->params !== null || $local->slot !== null ? $local : null;
        }
        if ($this->isDynamic($expr, $env)) {
            return null;
        }
        try {
            return Local::entry(...$this->evaluator->resolve($expr, $scope, []));
        } catch (TlaEvaluationError|TlaUnsupportedError) {
            return null;
        }
    }

    /** @param array<string, Local> $env */
    protected function isDynamic(OpApply $expr, array $env): bool
    {
        foreach ($expr->prefix as $index => $segment) {
            if ($segment->args !== [] || ($index === 0 && isset($env[$segment->name]))) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, Local> $env */
    private function name(OpApply $expr, Scope $scope, array $env): Piece
    {
        if ($expr->prefix === [] && isset($env[$expr->name])) {
            return $this->local($expr, $env[$expr->name], $scope, $env);
        }
        if ($this->isDynamic($expr, $env)) {
            return $this->leave($expr, $scope, $env);
        }
        try {
            [$name, $entry] = $this->evaluator->resolve($expr, $scope, []);
        } catch (TlaEvaluationError|TlaUnsupportedError) {
            return $this->leave($expr, $scope, $env);
        }
        return $this->entry($name, $entry, $expr->args, $scope, $env, $expr->span);
    }

    /** @param array<string, Local> $env */
    private function local(OpApply $expr, Local $local, Scope $scope, array $env): Piece
    {
        if ($expr->args === []) {
            if ($local->piece !== null) {
                return $local->piece;
            }
            if ($local->slot !== null) {
                return $this->slot($local->slot, $expr->name, $expr->span);
            }
            if ($local->isExpression()) {
                return $this->expression($local);
            }
            return $this->leave($expr, $scope, $env);
        }
        if ($local->entry !== null) {
            return $this->entry($local->name, $local->entry, $expr->args, $scope, $env, $expr->span);
        }
        if ($local->params !== null) {
            return $this->body($local->params, $expr->args, $local->expr, $local->scope, $local->env, $scope, $env) ?? $this->leave($expr, $scope, $env);
        }
        return $this->leave($expr, $scope, $env);
    }

    /** What is only known at run time to be a value or something that gives one. */
    private function slot(string $slot, string $name, Span $span): Piece
    {
        $key = ($this->isNext ? 'n' : '') . $slot;
        if (!isset($this->read[$key])) {
            $variable = $this->variable('t');
            $this->emit("{$variable} = {$slot};");
            $this->emit("if (!{$variable} instanceof Value) {");
            $this->maybe(function () use ($variable, $name, $span): void {
                $this->goOutward();
                $this->mark();
                $this->emit("{$variable} = \$e->readLocal({$variable}, {$this->constant($name)}, {$this->constant($span)});");
            });
            $this->emit('}');
            $this->read[$key] = Piece::value($variable);
        }
        return $this->read[$key];
    }

    /** A name that stands for an expression: evaluated at its first use, as a LetThunk is. */
    protected function expression(Local $local): Piece
    {
        if ($local->isNext !== $this->isNext) {
            // Its value in the other state is another.
            return $this->value($local->expr, $local->scope, $local->env);
        }
        $key = "m{$local->id}";
        if (isset($this->read[$key])) {
            return $this->read[$key];
        }
        $variable = "\$m{$local->id}";
        $high = "\$h{$local->id}";
        $kept = $this->kept[$local->id] ?? null;
        $this->repeated[$local->id] = ($this->repeated[$local->id] ?? 0) + $this->analysis->sizeOf($local->expr);
        if ($kept !== null && $kept->kind !== Piece::RANGE && $this->repeated[$local->id] > static::MAX_REPEATED) {
            $this->emit("if ({$variable} === null) {");
            $this->maybe(function () use ($local, $variable, $kept): void {
                $this->goOutward();
                $this->mark();
                $value = "\$e->force({$this->give($local)})";
                $this->emit("{$variable} = " . match ($kept->kind) {
                    Piece::INT => "Runtime::int({$value})",
                    Piece::BOOL => "{$value} === \$c[0]",
                    default => $value,
                } . ';');
            });
            $this->emit('}');
            return $this->read[$key] = $kept;
        }
        [$code, $piece] = $this->maybe(fn () => $this->capture(fn () => $this->value($local->expr, $local->scope, $local->env)));
        if ($code === '' && $piece->isPlain()) {
            return $piece;
        }
        if ($this->isConstant($local)) {
            [$evaluator, $expr, $scope] = [$this->evaluator, $local->expr, $local->scope];
            $once = $this->constant(new Once(static fn (): Value => $evaluator->evaluate($expr, $scope)));
            return $this->read[$key] = $this->call("{$once}->value ?? {$once}->get()");
        }
        $this->resets[$local->id][$variable] = true;
        $this->emit("if ({$variable} === null) {");
        $this->code .= $code;
        $this->emit("{$variable} = {$piece->code};");
        if ($piece->kind === Piece::RANGE) {
            $this->emit("{$high} = {$piece->high};");
        }
        $this->emit('}');
        $this->locals[$local->id] = $local;
        $this->kept[$local->id] = match ($piece->kind) {
            Piece::INT => Piece::int($variable, $piece->constant),
            Piece::BOOL => Piece::bool($variable, $piece->constant),
            Piece::RANGE => Piece::range($variable, $high, $piece->constant),
            default => Piece::value($variable, $piece->class, $piece->constant),
        };
        return $this->read[$key] = $this->kept[$local->id];
    }

    /** Whether a name always stands for the same value, whatever is bound around it and in whatever state. */
    private function isConstant(Local $local): bool
    {
        return $local->scope->model !== null && !$this->analysis->hasEffects($local->scope)
            && array_intersect_key($local->env, $this->evaluator->getNames($local->expr)) === []
            && $this->evaluator->isConstant($local->expr, $local->scope);
    }

    /**
     * A definition, a built-in operator, a constant or a variable, as
     * Compiler::compileCall.
     *
     * @param list<Expr> $args
     * @param array<string, Local> $env
     */
    protected function entry(string $name, Entry $entry, array $args, Scope $scope, array $env, Span $span): Piece
    {
        if ($entry instanceof DefinedOperator && count($entry->definition->params) === count($args)) {
            return $args === [] ? $this->definition($name, $entry, $span) : $this->definedCall($name, $entry, $args, $scope, $env, $span);
        }
        if ($args === []) {
            if ($entry instanceof DeclaredVariable) {
                return $this->stateVariable($entry, $span);
            }
            if ($entry instanceof DeclaredConstant) {
                return $this->declaredConstant($name, $entry, $span);
            }
            if ($entry instanceof DefinedFunction && $entry->constantValue !== null) {
                return $this->known($entry->constantValue);
            }
            if ($entry instanceof BuiltinOperator && $entry->arity === 0 && in_array($name, ['Nat', 'Int', 'BOOLEAN', 'STRING'], true)) {
                return $this->known(($entry->implementation)($this->evaluator, []));
            }
        }
        if ($entry instanceof BuiltinOperator && $entry->arity === count($args) && $entry->operatorParams === [] && $entry->name !== 'AssertError') {
            return $this->builtin($entry, $args, $scope, $env, $span);
        }
        $names = [];
        foreach ($args as $arg) {
            $names += array_intersect_key($env, $this->evaluator->getNames($arg));
        }
        return $this->call($this->constant($this->compiler->compileCall($name, $entry, $args, $scope, $names, $span)) . '(' . $this->locals($names) . ')');
    }

    /** A value that is known while writing. */
    protected function known(Value $value): Piece
    {
        return match (true) {
            $value instanceof IntValue => Piece::int($value->value < 0 ? "({$value->value})" : (string) $value->value, $value),
            $value instanceof BoolValue => Piece::bool($value->value ? 'true' : 'false', $value),
            $value instanceof IntervalValue => Piece::range($value->low < 0 ? "({$value->low})" : (string) $value->low, $value->high < 0 ? "({$value->high})" : (string) $value->high, $value),
            default => Piece::value($this->constant($value), constant: $value),
        };
    }

    private function stateVariable(DeclaredVariable $entry, Span $span): Piece
    {
        $name = $entry->name;
        $scope = $entry->scope;
        if ($scope->model !== null) {
            $key = ($this->isNext ? 'n ' : 's ') . $name;
            if (!isset($this->read[$key])) {
                $this->read[$key] = $this->readState($name, $span);
            }
            return $this->read[$key];
        }
        $this->dependsOnInstances = true;
        return $this->substituted($name, $entry, $scope, $span);
    }

    protected function readState(string $name, Span $span): Piece
    {
        $variable = $this->variable('t');
        $this->emit("{$variable} = " . ($this->isNext ? '$n' : '$s') . "[{$this->key($name)}] ?? \$e->failVariable({$this->constant($name)}, {$this->constant($span)}, " . ($this->isNext ? 'true' : 'false') . ');');
        return Piece::value($variable);
    }

    private function declaredConstant(string $name, DeclaredConstant $entry, Span $span): Piece
    {
        $scope = $entry->scope;
        if ($entry->arity === 0) {
            if ($scope->model !== null) {
                $value = $scope->model->getKnownConstant($name);
                if ($value !== null) {
                    return $this->known($value);
                }
            } elseif (!isset($this->evaluator->scopedConstants[$scope->moduleName][$name])) {
                return $this->substituted($name, $entry, $scope, $span);
            }
        }
        return $this->call($this->constant($this->compiler->compileCall($name, $entry, [], $scope, [], $span)) . '([])');
    }

    /** What an instance puts in place of a constant or variable of its module. */
    private function substituted(string $name, DeclaredVariable|DeclaredConstant $entry, Scope $scope, Span $span): Piece
    {
        $substitution = $scope->substitutions[$name] ?? null;
        if ($substitution !== null && ($this->analysis->sizeOf($substitution->expr) === 1)) {
            $env = [];
            foreach ($substitution->locals as $local => $value) {
                $env[$local] = $value instanceof Value ? Local::value($this->known($value)) : Local::slot($this->constant($value));
            }
            return $this->value($substitution->expr, $substitution->scope, $env);
        }
        $parent = $scope->parent?->entries[$name] ?? null;
        if ($substitution === null && $parent !== null) {
            return $this->entry($name, $parent, [], $scope, [], $span);
        }
        return $this->call($this->constant($this->compiler->compileCall($name, $entry, [], $scope, [], $span)) . '([])');
    }

    private function definition(string $name, DefinedOperator $entry, Span $span): Piece
    {
        if ($entry->constantValue !== null) {
            return $this->known($entry->constantValue);
        }
        $closure = fn (): string => $this->constant($this->compiler->compileCall($name, $entry, [], $entry->scope, [], $span));
        if ($this->evaluator->getLevel($name, $entry) === Levels::CONSTANT) {
            return $this->call("{$this->constant($entry)}->constantValue ?? {$closure()}([])");
        }
        $body = $entry->definition->body;
        $canWrite = !$this->compiler->isRecursive($entry) && $this->depth < self::MAX_DEPTH;
        if ($canWrite && $this->analysis->sizeOf($body) <= 6) {
            return $this->inside($body, $entry->scope, []);
        }
        $entry->isStateFunction ??= $this->evaluator->isStateFunction($body, $entry->scope);
        if ($entry->isStateFunction) {
            // Kept for the state: other expressions often name it too.
            $this->dependsOnInstances = true;
            $constant = $this->constant($entry);
            return $this->call("{$constant}->stateNumber === \$e->stateNumber ? {$constant}->stateValue : {$closure()}([])");
        }
        if ($canWrite && $this->analysis->sizeOf($body) <= self::MAX_BODY) {
            return $this->inside($body, $entry->scope, []);
        }
        return $this->call("(\$e->getCode({$this->constant($entry)}))([])");
    }

    /**
     * The body of a definition.
     *
     * @param array<string, Local> $env
     */
    protected function inside(Expr $body, Scope $scope, array $env): Piece
    {
        $this->depth++;
        try {
            return $this->value($body, $scope, $env);
        } finally {
            $this->depth--;
        }
    }

    /**
     * The body of an operator, with its parameters bound to the arguments; null when it cannot be written here.
     *
     * @param list<OpDecl> $params
     * @param list<Expr> $args
     * @param array<string, Local> $bodyEnv
     * @param array<string, Local> $env
     */
    private function body(array $params, array $args, Expr $body, Scope $bodyScope, array $bodyEnv, Scope $scope, array $env): ?Piece
    {
        if (count($params) !== count($args) || $this->depth >= self::MAX_DEPTH || $this->analysis->sizeOf($body) > self::MAX_BODY || $this->nodes > static::MAX_NODES) {
            return null;
        }
        $saved = $this->code;
        foreach ($params as $index => $param) {
            $local = $param->arity > 0 ? $this->bindOperator($args[$index], $scope, $env) : $this->bind($args[$index], $scope, $env);
            if ($local === null) {
                $this->code = $saved;
                return null;
            }
            $bodyEnv[$param->name] = $local;
        }
        return $this->inside($body, $bodyScope, $bodyEnv);
    }

    /**
     * @param list<Expr> $args
     * @param array<string, Local> $env
     */
    private function definedCall(string $name, DefinedOperator $entry, array $args, Scope $scope, array $env, Span $span): Piece
    {
        $params = $entry->definition->params;
        $isRemembered = $this->evaluator->isMemoizable($name, $entry);
        if ((!$isRemembered || $this->analysis->isSmall($entry)) && !$this->compiler->isRecursive($entry)) {
            $written = $this->body($params, $args, $entry->definition->body, $entry->scope, [], $scope, $env);
            if ($written !== null) {
                return $written;
            }
        }
        // Before the operator asks for them only when nobody can tell.
        $canHurry = !$this->analysis->hasEffects($scope) && array_filter($params, static fn (OpDecl $param) => $param->arity > 0) === [];
        $isPrimed = $this->analysis->hasPrimes($entry);
        $given = [];
        foreach ($params as $index => $param) {
            $arg = $args[$index];
            $given[] = $param->arity > 0
                ? $this->giveOperator($arg, $scope, $env)
                : $this->giveArgument($arg, $scope, $env, $canHurry && !$isPrimed, $this->analysis->forces($entry, $index));
        }
        if ($isRemembered) {
            return $this->call("\$e->callEntry({$this->constant($name)}, {$this->constant($entry)}, [" . implode(', ', $given) . "], {$this->constant($span)})");
        }
        $items = [];
        foreach ($params as $index => $param) {
            $items[] = "{$this->key($param->name)} => {$given[$index]}";
        }
        $constant = $this->constant($entry);
        return $this->call("({$constant}->code ?? \$e->getCode({$constant}))([" . implode(', ', $items) . '])');
    }

    /** @param array<string, Local> $env */
    private function giveOperator(Expr $arg, Scope $scope, array $env): string
    {
        $local = $this->bindOperator($arg, $scope, $env);
        if ($local !== null && $local->slot === null) {
            return $this->give($local);
        }
        $names = array_intersect_key($env, $this->evaluator->getNames($arg));
        $this->goOutward();
        $this->mark();
        return "\$e->toOperator({$this->constant($arg)}, {$this->constant($scope)}, {$this->locals($names)})";
    }

    /**
     * An argument for a call of other code: a value when there is one, or else something to evaluate later.
     *
     * @param bool $canHurry whether it may be evaluated before the call, when that is cheap
     * @param bool $isForced whether the call always evaluates it
     * @param array<string, Local> $env
     */
    private function giveArgument(Expr $arg, Scope $scope, array $env, bool $canHurry, bool $isForced): string
    {
        $local = $this->bind($arg, $scope, $env);
        if ($local->piece !== null) {
            return $this->box($local->piece);
        }
        if ($local->slot !== null) {
            $this->goOutward();
            $this->mark();
            return "\$e->passLocal({$local->slot}, {$this->constant($arg->name)}, {$this->constant($arg->span)})";
        }
        if ($arg instanceof NumberLiteral || $arg instanceof StringLiteral || $arg instanceof BoolLiteral) {
            return $this->box($this->hold($this->value($arg, $scope, $env)));
        }
        $slots = [];
        if (!$canHurry || (!$isForced && !$this->isCheap($arg, $scope, $env, $slots))) {
            return $this->give($local);
        }
        [$code, $piece] = $this->maybe(fn () => $this->capture(fn () => $this->expression($local)));
        if ($code === '') {
            return $this->box($piece);
        }
        $variable = $this->variable('a');
        $otherwise = $this->give($local);
        if ($slots !== []) {
            // What is not evaluated yet may take long, or never end.
            $this->emit('if (' . implode(' && ', array_map(static fn (string $slot) => "{$slot} instanceof Value", array_keys($slots))) . ') {');
        }
        $this->emit('try {');
        $this->code .= $code;
        $this->emit("{$variable} = {$this->box($piece)};");
        // It only matters if the operator uses it.
        $this->emit('} catch (TlaError) {');
        $this->emit("{$variable} = {$otherwise};");
        $this->emit('}');
        if ($slots !== []) {
            $this->emit('} else {');
            $this->emit("{$variable} = {$otherwise};");
            $this->emit('}');
        }
        return $variable;
    }

    /**
     * Whether evaluating an expression takes no longer than putting it off, and
     * always ends: names, literals, fields, applications and arithmetic.
     *
     * @param array<string, Local> $env
     * @param array<string, true> $slots receives what must be a value already
     */
    private function isCheap(Expr $expr, Scope $scope, array $env, array &$slots): bool
    {
        if ($this->analysis->sizeOf($expr) > 8) {
            return false;
        }
        switch ($expr::class) {
            case NumberLiteral::class:
            case StringLiteral::class:
            case BoolLiteral::class:
                return true;
            case FieldAccess::class:
                return $this->isCheap($expr->record, $scope, $env, $slots);
            case FunctionApply::class:
                // Not a function that is computed on demand, which may be the one around.
                $isData = !$expr->function instanceof OpApply || !isset($env[$expr->function->name]) || $env[$expr->function->name]->piece !== null || !$this->analysis->hasFunctions($scope);
                return $isData && $this->areCheap([$expr->function, ...$expr->args], $scope, $env, $slots);
            case Tuple::class:
                return $this->areCheap($expr->elements, $scope, $env, $slots);
            case Binary::class:
                return in_array($expr->operator, ['+', '-', '<', '>', '<=', '>=', '='], true) && !isset($env[$expr->operator])
                    && ($expr->operator === '=' || ($scope->entries[$expr->operator] ?? null) instanceof BuiltinOperator)
                    && $this->areCheap([$expr->left, $expr->right], $scope, $env, $slots);
            case OpApply::class:
                if ($expr->args !== [] || $expr->prefix !== []) {
                    return false;
                }
                $local = $env[$expr->name] ?? null;
                if ($local === null) {
                    $entry = $scope->entries[$expr->name] ?? null;
                    return $entry instanceof DeclaredVariable && $entry->scope->model !== null
                        || $entry instanceof DeclaredConstant && $entry->scope->model?->getKnownConstant($expr->name) !== null;
                }
                if ($local->slot !== null) {
                    $slots[$local->slot] = true;
                    return true;
                }
                return $local->piece !== null || ($local->isExpression() && $local->isNext === $this->isNext
                    && (isset($this->read["m{$local->id}"]) || $this->isCheap($local->expr, $local->scope, $local->env, $slots)));
        }
        return false;
    }

    /**
     * @param array<array-key, Expr> $exprs
     * @param array<string, Local> $env
     * @param array<string, true> $slots
     */
    private function areCheap(array $exprs, Scope $scope, array $env, array &$slots): bool
    {
        foreach ($exprs as $expr) {
            if (!$this->isCheap($expr, $scope, $env, $slots)) {
                return false;
            }
        }
        return true;
    }

    // Built-in operators

    /**
     * @param list<Expr> $args
     * @param array<string, Local> $env
     */
    private function builtin(BuiltinOperator $entry, array $args, Scope $scope, array $env, Span $span): Piece
    {
        $pieces = array_map(fn (Expr $arg) => $this->hold($this->value($arg, $scope, $env)), $args);
        $is = static fn (string $module): bool => ($entry === (StandardModules::get($module)[$entry->name] ?? null));
        $general = fn (): string => "{$this->constant($entry->implementation)}(\$e, [" . implode(', ', array_map($this->box(...), $pieces)) . '])';
        $isKnown = array_filter($pieces, static fn (Piece $piece) => $piece->constant === null) === [];
        if ($isKnown && $entry->arity === 1 && $is('Integers')) {
            try {
                return $this->known(($entry->implementation)($this->evaluator, [$pieces[0]->constant]));
            } catch (TlaEvaluationError) {
                // An error for when it is evaluated.
            }
        }
        if ($is('Naturals') && $entry->arity === 2) {
            [$left, $right] = $pieces;
            if ($isKnown && $entry->name !== '^') {
                try {
                    return $this->known(($entry->implementation)($this->evaluator, [$left->constant, $right->constant]));
                } catch (TlaEvaluationError) {
                    // An error for when it is evaluated.
                }
            }
            [$a, $b] = [self::int($left), self::int($right)];
            $isInt = implode(' && ', array_filter([self::intTest($left), self::intTest($right)]));
            if ($a !== null && $b !== null && $entry->name === '..') {
                if ($isInt !== '') {
                    $this->emit("if (!({$isInt})) {");
                    $this->mark($span);
                    $this->emit("{$general()};");
                    $this->emit('}');
                }
                return $this->hold(Piece::range($a, $b));
            }
            if ($a !== null && $b !== null && in_array($entry->name, ['+', '-', '*', '%', '\div'], true)) {
                $variable = $this->variable('t');
                [$test, $code] = match ($entry->name) {
                    '%' => ["{$b} > 0 && {$a} >= 0", "{$a} % {$b}"],
                    '\div' => ["{$b} > 0 && {$a} >= 0", "intdiv({$a}, {$b})"],
                    default => ["({$variable} = {$a} {$entry->name} {$b}) >= -2147483648 && {$variable} <= 2147483647", $variable],
                };
                $test = implode(' && ', array_filter([$isInt, $test]));
                $this->emit("if ({$test}) {");
                if ($code !== $variable) {
                    $this->emit("{$variable} = {$code};");
                }
                $this->emit('} else {');
                $this->mark($span);
                $this->emit("{$variable} = Runtime::int({$general()});");
                $this->emit('}');
                return Piece::int($variable);
            }
        }
        [$first] = [...$pieces, null];
        if ($entry->name === 'Len' && $is('Sequences') && $first->kind === Piece::VALUE) {
            $variable = $this->variable('t');
            $this->emit("if ({$first->code} instanceof TupleValue) {");
            $this->emit("{$variable} = count({$first->code}->elements);");
            $this->emit('} else {');
            $this->mark($span);
            $this->emit("{$variable} = Runtime::int({$general()});");
            $this->emit('}');
            return Piece::int($variable);
        }
        if (in_array($entry->name, ['Head', 'Append'], true) && $is('Sequences') && $first->kind === Piece::VALUE) {
            $variable = $this->variable('t');
            $this->emit("if ({$first->code} instanceof TupleValue" . ($entry->name === 'Head' ? " && isset({$first->code}->elements[0])" : '') . ') {');
            $this->emit($entry->name === 'Head' ? "{$variable} = {$first->code}->elements[0];" : "{$variable} = new TupleValue([...{$first->code}->elements, {$this->box($pieces[1])}]);");
            $this->emit('} else {');
            $this->mark($span);
            $this->emit("{$variable} = {$general()};");
            $this->emit('}');
            return Piece::value($variable, $entry->name === 'Append' ? TupleValue::class : null);
        }
        if ($entry->name === 'Cardinality' && $is('FiniteSets') && $first->kind === Piece::VALUE) {
            $variable = $this->variable('t');
            if ($first->class === EnumSetValue::class) {
                $this->emit("{$variable} = {$first->code}->size();");
                return Piece::int($variable);
            }
            $this->emit("if ({$first->code} instanceof EnumSetValue) {");
            $this->emit("{$variable} = {$first->code}->size();");
            $this->emit('} else {');
            $this->mark($span);
            $this->emit("{$variable} = Runtime::int({$general()});");
            $this->emit('}');
            return Piece::int($variable);
        }
        if (array_filter(['Naturals', 'Integers', 'Sequences', 'FiniteSets'], $is) !== []) {
            $variable = $this->variable('t');
            $this->mark($span);
            $this->emit("{$variable} = {$general()};");
            return Piece::value($variable);
        }
        return $this->call($general(), $span);
    }

    // Expressions

    /** @param array<string, Local> $env */
    protected function value(Expr $expr, Scope $scope, array $env): Piece
    {
        if (++$this->nodes > static::MAX_NODES && $this->analysis->sizeOf($expr) > 3) {
            return $this->apart($expr, $scope, $env);
        }
        if ($this->compiler->isBool($expr, $scope, $env)) {
            $code = $this->writeBool($expr, $scope, $env);
            return Piece::bool($code, in_array($code, ['true', 'false'], true) ? BoolValue::of($code === 'true') : null);
        }
        switch ($expr::class) {
            case OpApply::class:
                return $this->name($expr, $scope, $env);
            case NumberLiteral::class:
                return $expr->isReal || strlen($expr->value) > 10 || (int) $expr->value > IntValue::MAX
                    ? $this->leave($expr, $scope, $env)
                    : $this->known(IntValue::of((int) $expr->value));
            case StringLiteral::class:
                return $this->known(new StringValue($expr->value));
            case Binary::class:
                return $this->binary($expr, $scope, $env);
            case Unary::class:
                return $this->unary($expr, $scope, $env);
            case Postfix::class:
                return $expr->operator === "'" ? $this->primed($expr->operand, $scope, $env) : $this->leave($expr, $scope, $env);
            case Choose::class:
                return $this->choose($expr, $scope, $env);
            case SetEnum::class:
                return $this->setEnum($expr, $scope, $env);
            case SetFilter::class:
                return $this->filter($expr, $scope, $env);
            case SetMap::class:
                return $this->map($expr, $scope, $env);
            case Tuple::class:
                $pieces = array_map(fn (Expr $element) => $this->hold($this->value($element, $scope, $env)), $expr->elements);
                return $this->made(TupleValue::class, 'new TupleValue([' . implode(', ', array_map($this->box(...), $pieces)) . '])', $pieces);
            case CartesianProduct::class:
                $pieces = array_map(fn (Expr $set) => $this->set($set, $scope, $env), $expr->sets);
                return $this->made(ProductSetValue::class, 'new ProductSetValue([' . implode(', ', array_map($this->box(...), $pieces)) . '])', $pieces);
            case FunctionCtor::class:
                return $this->function($expr, $scope, $env);
            case FunctionApply::class:
                return $this->apply($expr, $scope, $env);
            case FunctionSet::class:
                $pieces = [$this->set($expr->domain, $scope, $env), $this->set($expr->range, $scope, $env)];
                return $this->made(FunctionSetValue::class, "new FunctionSetValue({$this->box($pieces[0])}, {$this->box($pieces[1])})", $pieces);
            case RecordCtor::class:
                $fields = $expr->fields;
                ksort($fields, SORT_STRING);
                $pieces = array_map(fn (Expr $field) => $this->hold($this->value($field, $scope, $env)), $fields);
                return $this->made(RecordValue::class, 'new RecordValue([' . $this->items($pieces) . '], true)', $pieces);
            case RecordSet::class:
                $pieces = array_map(fn (Expr $field) => $this->set($field, $scope, $env), $expr->fields);
                return $this->made(RecordSetValue::class, 'new RecordSetValue([' . $this->items($pieces) . '])', $pieces);
            case FieldAccess::class:
                return $this->field($expr, $scope, $env);
            case Except::class:
                return $this->except($expr, $scope, $env);
            case At::class:
                return isset($env['@']) ? $this->local(new OpApply('@', [], [], $expr->span), $env['@'], $scope, $env) : $this->leave($expr, $scope, $env);
            case IfThenElse::class:
                $condition = $this->bool($expr->condition, $scope, $env);
                return $this->choice([
                    [$condition, fn () => $this->value($expr->then, $scope, $env)],
                    [null, fn () => $this->value($expr->else, $scope, $env)],
                ]);
            case CaseExpr::class:
                return $this->caseOf($expr, $scope, $env);
            case LetIn::class:
                return $this->value($expr->body, $scope, $this->let($expr, $scope, $env));
            case Label::class:
                return $this->value($expr->body, $scope, $env);
        }
        return $this->leave($expr, $scope, $env);
    }

    /**
     * A new object, or the same one each time when it is made of constants.
     *
     * @param class-string<Value> $class
     * @param array<array-key, Piece> $pieces
     */
    private function made(string $class, string $code, array $pieces): Piece
    {
        foreach ($pieces as $piece) {
            if ($piece->constant === null) {
                $variable = $this->variable('t');
                $this->emit("{$variable} = {$code};");
                return Piece::value($variable, $class);
            }
        }
        $values = array_map(static fn (Piece $piece) => $piece->constant, $pieces);
        return $this->known(match ($class) {
            TupleValue::class => new TupleValue($values),
            RecordValue::class => new RecordValue($values),
            ProductSetValue::class => new ProductSetValue($values),
            RecordSetValue::class => new RecordSetValue($values),
            FunctionSetValue::class => new FunctionSetValue(...$values),
        });
    }

    /** @param array<string, Piece> $pieces */
    protected function items(array $pieces): string
    {
        $items = [];
        foreach ($pieces as $name => $piece) {
            $items[] = "{$this->key((string) $name)} => {$this->box($piece)}";
        }
        return implode(', ', $items);
    }

    /**
     * The value of the first case whose condition holds. The last has none.
     *
     * @param list<array{string|null, \Closure(): Piece}> $cases with conditions that need no code before them
     */
    private function choice(array $cases): Piece
    {
        $written = [];
        foreach ($cases as [$condition, $write]) {
            $written[] = [$condition, ...$this->maybe(fn () => $this->capture($write))];
        }
        $kinds = array_unique(array_map(static fn (array $case) => $case[2]->kind, $written));
        $classes = array_unique(array_map(static fn (array $case) => $case[2]->class, $written));
        $kind = count($kinds) === 1 && $kinds[0] !== Piece::RANGE ? $kinds[0] : Piece::VALUE;
        if (count($written) === 2 && $written[0][1] === '' && $written[1][1] === '' && $kind !== Piece::VALUE) {
            $code = "({$written[0][0]} ? {$written[0][2]->code} : {$written[1][2]->code})";
            return $kind === Piece::INT ? Piece::int($code) : Piece::bool($code);
        }
        $variable = $this->variable('t');
        foreach ($written as $index => [$condition, $code, $piece]) {
            $this->emit(($index === 0 ? '' : '} else') . ($condition === null ? ' {' : "if ({$condition}) {"));
            $this->code .= $code;
            $this->emit("{$variable} = " . ($kind === Piece::VALUE ? $this->box($piece) : $piece->code) . ';');
        }
        $this->emit('}');
        return match ($kind) {
            Piece::INT => Piece::int($variable),
            Piece::BOOL => Piece::bool($variable),
            default => Piece::value($variable, count($kinds) === 1 && $kinds[0] === Piece::VALUE && count($classes) === 1 ? $classes[0] : null),
        };
    }

    /** @param array<string, Local> $env */
    private function caseOf(CaseExpr $expr, Scope $scope, array $env): Piece
    {
        // One inside the other: the condition of an arm is evaluated only when those before it do not hold.
        $write = function (int $index) use (&$write, $expr, $scope, $env): Piece {
            if (!isset($expr->arms[$index])) {
                return $expr->other !== null
                    ? $this->value($expr->other, $scope, $env)
                    : $this->fail(new TlaEvaluationError('Attempted to evaluate a CASE with no conditions true.', $expr->span));
            }
            $condition = $this->bool($expr->arms[$index]->condition, $scope, $env);
            return $this->choice([
                [$condition, fn () => $this->value($expr->arms[$index]->value, $scope, $env)],
                [null, static fn () => $write($index + 1)],
            ]);
        };
        return $write(0);
    }

    protected function fail(TlaEvaluationError|TlaUnsupportedError $error): Piece
    {
        $this->emit("throw {$this->constant($error)};");
        return Piece::value('$c[0]');
    }

    /**
     * The names around the body of a LET.
     *
     * @param array<string, Local> $env
     * @return array<string, Local>
     */
    protected function let(LetIn $expr, Scope $scope, array $env): array
    {
        $isPlain = array_filter($expr->definitions, static fn (object $definition) => !$definition instanceof OperatorDef) === [];
        if ($isPlain) {
            foreach ($expr->definitions as $definition) {
                if ($definition->params === []) {
                    $env[$definition->name] = $this->bind($definition->body, $scope, $env);
                } else {
                    $id = ++$this->counter;
                    $this->emit("/*:{$id}:*/");
                    $env[$definition->name] = Local::operator($definition->name, $definition->params, $definition->body, $scope, $env, $id);
                }
            }
            return $env;
        }
        $names = [];
        $defined = [];
        foreach ($expr->definitions as $definition) {
            $names += array_intersect_key($env, $this->evaluator->getNames($definition));
            if (isset($definition->name)) {
                $defined[] = $definition->name;
            }
        }
        $this->goOutward();
        $this->mark();
        $variable = $this->variable('l');
        $this->emit("{$variable} = \$e->bindLet({$this->constant($expr->definitions)}, {$this->constant($scope)}, {$this->locals($names)});");
        foreach ($defined as $name) {
            $env[$name] = Local::slot("{$variable}[{$this->key($name)}]");
        }
        return $env;
    }

    /**
     * The value of an expression in the next state, as Compiler::compilePrimed.
     *
     * @param array<string, Local> $env
     */
    protected function primed(Expr $expr, Scope $scope, array $env): Piece
    {
        $error = new TlaEvaluationError('A primed expression can only be evaluated in an action', $expr->span);
        if ($this->isNext) {
            return $this->fail($error);
        }
        $this->needNext($error);
        $wasOutward = $this->isOutward;
        $this->isNext = true;
        $this->isOutward = false;
        try {
            [$code, $piece] = $this->capture(fn () => $this->hold($this->value($expr, $scope, $env)));
            $isOutward = $this->isOutward;
        } finally {
            $this->isNext = false;
            $this->isOutward = $wasOutward;
        }
        if ($isOutward) {
            $this->goOutward();
            $saved = $this->variable('x');
            $this->emit("{$saved} = \$e->enterNext();");
            $this->emit('try {');
            $this->code .= $code;
            $this->emit('} finally {');
            $this->emit("\$e->leaveNext({$saved});");
            $this->emit('}');
        } else {
            $this->code .= $code;
        }
        return $piece;
    }

    /** Fails when there is no next state. */
    protected function needNext(TlaEvaluationError $error): void
    {
        if (!isset($this->read['next'])) {
            $this->emit('if ($n === null) {');
            $this->emit("throw {$this->constant($error)};");
            $this->emit('}');
            $this->read['next'] = Piece::bool('true');
        }
    }

    /** @param array<string, Local> $env */
    private function apply(FunctionApply $expr, Scope $scope, array $env): Piece
    {
        $function = $this->hold($this->value($expr->function, $scope, $env));
        $arg = $this->hold($this->value(count($expr->args) === 1 ? $expr->args[0] : new Tuple($expr->args, $expr->span), $scope, $env));
        return $this->applied($function, $arg, $expr->span);
    }

    private function applied(Piece $function, Piece $arg, Span $span): Piece
    {
        $variable = $this->variable('t');
        if ($function->constant instanceof FunctionLike && $arg->constant !== null) {
            try {
                $value = $function->constant->apply($arg->constant);
                if ($value !== null) {
                    return $this->known($value);
                }
            } catch (TlaEvaluationError) {
                // An error for when it is evaluated.
            }
        }
        $slow = "{$variable} = Runtime::apply({$this->box($function)}, {$this->box($arg)}, {$this->constant($span)});";
        if ($function->kind !== Piece::VALUE) {
            $this->mark($span);
            $this->emit($slow);
            return Piece::value($variable);
        }
        $f = $function->code;
        if ($arg->kind === Piece::INT) {
            $this->emit("if ({$f} instanceof TupleValue && isset({$f}->elements[{$arg->code} - 1])) {");
            $this->emit("{$variable} = {$f}->elements[{$arg->code} - 1];");
            $this->emit('} else {');
            $this->mark($span);
            $this->emit($slow);
            $this->emit('}');
            return Piece::value($variable);
        }
        if ($arg->constant instanceof StringValue) {
            $this->emit("if ({$f} instanceof RecordValue && isset({$f}->fields[{$this->key($arg->constant->value)}])) {");
            $this->emit("{$variable} = {$f}->fields[{$this->key($arg->constant->value)}];");
            $this->emit('} else {');
            $this->mark($span);
            $this->emit($slow);
            $this->emit('}');
            return Piece::value($variable);
        }
        $this->mark($span);
        $isInt = $arg->kind === Piece::VALUE && ($arg->class === null || $arg->class === IntValue::class);
        $this->emit("if (!{$f} instanceof FunctionValue || ({$variable} = {$f}->apply({$this->box($arg)})) === null) {");
        if ($isInt) {
            $this->emit("if ({$f} instanceof TupleValue && {$arg->code} instanceof IntValue && isset({$f}->elements[{$arg->code}->value - 1])) {");
            $this->emit("{$variable} = {$f}->elements[{$arg->code}->value - 1];");
            $this->emit('} else {');
        }
        $this->emit($slow);
        if ($isInt) {
            $this->emit('}');
        }
        $this->emit('}');
        return Piece::value($variable);
    }

    /** @param array<string, Local> $env */
    private function field(FieldAccess $expr, Scope $scope, array $env): Piece
    {
        $record = $this->hold($this->value($expr->record, $scope, $env));
        $variable = $this->variable('t');
        $key = $this->key($expr->field);
        $isValue = $record->kind === Piece::VALUE;
        if ($isValue) {
            $this->emit("if ({$record->code} instanceof RecordValue && isset({$record->code}->fields[{$key}])) {");
            $this->emit("{$variable} = {$record->code}->fields[{$key}];");
            $this->emit('} else {');
        }
        $this->mark($expr->span);
        $this->emit("{$variable} = Runtime::field({$this->box($record)}, {$this->constant(new StringValue($expr->field))}, {$this->constant($expr->span)});");
        if ($isValue) {
            $this->emit('}');
        }
        return Piece::value($variable);
    }

    /** @param array<string, Local> $env */
    private function except(Except $expr, Scope $scope, array $env): Piece
    {
        $value = $this->hold($this->value($expr->function, $scope, $env));
        $onMissing = $this->constant($this->compiler->missingIndex($expr->span));
        return $this->at($expr->span, function () use ($value, $expr, $scope, $env, $onMissing): Piece {
            foreach ($expr->updates as $update) {
                $value = $this->update($value, $update->path, 0, $update->value, $update->span, $scope, $env, $onMissing);
            }
            return $value;
        });
    }

    /**
     * One change of an EXCEPT, from a step of its path on; as Compiler::update.
     *
     * @param list<list<Expr>|string> $path
     * @param array<string, Local> $env
     */
    private function update(Piece $function, array $path, int $depth, Expr $value, Span $bang, Scope $scope, array $env, string $onMissing): Piece
    {
        $function = $function->kind === Piece::VALUE ? $function : $this->hold(Piece::value($this->box($function)));
        $f = $function->code;
        $step = $path[$depth];
        $isLast = $depth === count($path) - 1;
        // Checked before the index is evaluated.
        if ($function->class === null) {
            $this->emit("if (!{$f} instanceof FunctionLike) {");
            $this->emit("Runtime::old({$f}, {$f}, {$this->constant($value->span)}, {$onMissing});");
            $this->emit('}');
        }
        $arg = is_string($step)
            ? $this->known(new StringValue($step))
            : $this->hold($this->value(count($step) === 1 ? $step[0] : new Tuple($step, Compiler::spanOfStep($bang, $depth)), $scope, $env));
        $old = $this->variable('t');
        $slow = "{$old} = Runtime::old({$f}, {$this->box($arg)}, {$this->constant($value->span)}, {$onMissing});";
        $fast = match (true) {
            $arg->kind === Piece::INT => ['TupleValue', "{$f}->elements[{$arg->code} - 1]"],
            $arg->constant instanceof StringValue => ['RecordValue', "{$f}->fields[{$this->key($arg->constant->value)}]"],
            default => null,
        };
        if ($fast !== null) {
            $this->emit("if ({$f} instanceof {$fast[0]} && isset({$fast[1]})) {");
            $this->emit("{$old} = {$fast[1]};");
            $this->emit('} else {');
        }
        $this->mark();
        $this->emit($slow);
        if ($fast !== null) {
            $this->emit('}');
        }
        $result = $this->variable('t');
        $this->emit("if ({$old} === null) {");
        $this->emit("{$result} = {$f};");
        $this->emit('} else {');
        $this->maybe(function () use ($path, $depth, $value, $bang, $scope, $env, $onMissing, $isLast, $old, $arg, $f, $fast, $result): void {
            $new = $isLast
                ? $this->value($value, $scope, [...$env, '@' => Local::value(Piece::value($old))])
                : $this->update(Piece::value($old), $path, $depth + 1, $value, $bang, $scope, $env, $onMissing);
            $new = $this->hold($new);
            if ($fast !== null) {
                $parts = $this->variable('t');
                $this->emit("if ({$f} instanceof {$fast[0]}) {");
                $this->emit("{$parts} = {$f}->" . ($fast[0] === 'TupleValue' ? 'elements' : 'fields') . ';');
                $this->emit("{$parts}[" . ($fast[0] === 'TupleValue' ? "{$arg->code} - 1" : $this->key($arg->constant->value)) . "] = {$this->box($new)};");
                $this->emit("{$result} = new {$fast[0]}({$parts}" . ($fast[0] === 'TupleValue' ? '' : ', true') . ');');
                $this->emit('} else {');
            }
            $this->mark();
            $this->emit("{$result} = Runtime::with({$f}, {$this->box($arg)}, {$this->box($new)});");
            if ($fast !== null) {
                $this->emit('}');
            }
        });
        $this->emit('}');
        return Piece::value($result);
    }

    // Sets

    /**
     * An expression that must be a set.
     *
     * @param array<string, Local> $env
     */
    protected function set(Expr $expr, Scope $scope, array $env): Piece
    {
        $piece = $this->hold($this->value($expr, $scope, $env));
        if ($piece->kind === Piece::RANGE || ($piece->class !== null && is_subclass_of($piece->class, SetValue::class))) {
            return $piece;
        }
        if ($piece->kind !== Piece::VALUE) {
            $piece = $this->hold(Piece::value($this->box($piece)));
        }
        $this->emit("if (!{$piece->code} instanceof SetValue) {");
        $this->emit("\$e->toSet({$piece->code}, {$this->constant($expr)});");
        $this->emit('}');
        return $piece;
    }

    /**
     * The set of a bound, which must be finite to be enumerated.
     *
     * @param array<string, Local> $env
     */
    protected function boundSet(Bound $bound, Scope $scope, array $env, bool $mustEnumerate): Piece
    {
        if ($bound->set === null) {
            $this->emit('throw ' . $this->constant(new TlaEvaluationError('TLC cannot handle the unbounded quantifier over `' . implode(', ', $bound->names) . '`', $bound->span)) . ';');
            return $this->known(new EnumSetValue([]));
        }
        $set = $this->set($bound->set, $scope, $env);
        if ($mustEnumerate && $set->kind === Piece::VALUE && $set->class !== EnumSetValue::class) {
            $this->emit("if (!{$set->code} instanceof EnumSetValue) {");
            $this->mark();
            $this->emit("Runtime::finite({$set->code}, {$this->constant($bound->set->span)});");
            $this->emit('}');
        }
        return $set;
    }

    /** Whether a known set is small enough to enumerate while writing. */
    private static function isListed(?Value $set): bool
    {
        return $set instanceof SetValue && $set->isFinite() && \TlaPhp\Eval\Randomness::estimateSize($set) <= min(self::MAX_ELEMENTS, SetValue::$maxSize);
    }

    /** Opens a loop over a finite set, and gives its element. */
    protected function loop(Piece $set): Piece
    {
        $variable = $this->variable('v');
        if ($set->kind === Piece::RANGE) {
            $this->emit("for ({$variable} = {$set->code}; {$variable} <= {$set->high}; {$variable}++) {");
            return Piece::int($variable);
        }
        if (self::isListed($set->constant)) {
            $elements = iterator_to_array($set->constant->iterate(), false);
            $classes = array_values(array_unique(array_map(static fn (Value $element) => $element::class, $elements)));
            if ($classes === [IntValue::class]) {
                $this->emit("foreach ({$this->constant(array_map(static fn (IntValue $element) => $element->value, $elements))} as {$variable}) {");
                return Piece::int($variable);
            }
            $this->emit("foreach ({$this->constant($elements)} as {$variable}) {");
            return Piece::value($variable, count($classes) === 1 ? $classes[0] : null);
        }
        $this->mark();
        $this->emit("foreach ({$set->code}->" . ($set->class === EnumSetValue::class ? 'getElements' : 'iterate') . "() as {$variable}) {");
        return Piece::value($variable);
    }

    /**
     * Gives an element to the names of a bound: one, or those of a tuple.
     *
     * @param array<string, Local> $env
     * @return array<string, Local>
     */
    protected function bindElement(Bound $bound, string $name, Piece $element, array $env): array
    {
        if (!$bound->isTuple) {
            $env[$name] = Local::value($element);
            return $env;
        }
        $parts = $this->variable('t');
        $this->mark();
        $this->emit("{$parts} = Runtime::parts(\$e, {$this->constant($bound)}, {$this->box($element)});");
        foreach ($bound->names as $index => $part) {
            $env[$part] = Local::value(Piece::value("{$parts}[{$index}]"));
        }
        return $env;
    }

    /**
     * Loops over every assignment of the names of some bounds.
     *
     * @param list<Bound> $bounds
     * @param list<Piece> $sets of each bound
     * @param array<string, Local> $env
     * @param \Closure(array<string, Local>, int): void $write what is inside the loops, given how many there are
     */
    protected function loops(array $bounds, array $sets, array $env, \Closure $write): void
    {
        $binders = [];
        foreach ($bounds as $position => $bound) {
            foreach ($bound->isTuple ? [''] : $bound->names as $name) {
                $binders[] = [$bound, $name, $sets[$position]];
            }
        }
        $this->maybe(function () use ($binders, $env, $write): void {
            foreach ($binders as [$bound, $name, $set]) {
                $env = $this->bindElement($bound, $name, $this->loop($set), $env);
            }
            $write($env, count($binders));
        });
        $this->emit(str_repeat('}', count($binders)));
    }

    /** @param array<string, Local> $env */
    private function setEnum(SetEnum $expr, Scope $scope, array $env): Piece
    {
        $pieces = array_map(fn (Expr $element) => $this->hold($this->value($element, $scope, $env)), $expr->elements);
        if (array_filter($pieces, static fn (Piece $piece) => $piece->constant === null) === []) {
            try {
                return $this->known(Values::makeSet(array_map(static fn (Piece $piece) => $piece->constant, $pieces)));
            } catch (TlaEvaluationError) {
                // An error for when it is evaluated.
            }
        }
        $variable = $this->variable('t');
        $elements = '[' . implode(', ', array_map($this->box(...), $pieces)) . ']';
        $this->mark($expr->span);
        $this->emit("{$variable} = " . (count($pieces) === 1 ? "new EnumSetValue({$elements});" : "Values::makeSet({$elements});"));
        return Piece::value($variable, EnumSetValue::class);
    }

    /** @param array<string, Local> $env */
    private function binary(Binary $expr, Scope $scope, array $env): Piece
    {
        if (in_array($expr->operator, ['\cup', '\cap', '\\'], true)) {
            return $this->at($expr->span, function () use ($expr, $scope, $env): Piece {
                $left = $this->set($expr->left, $scope, $env);
                $right = $this->set($expr->right, $scope, $env);
                if (self::isListed($left->constant) && self::isListed($right->constant)) {
                    try {
                        return $this->known(Compiler::setOperation($expr->operator, $left->constant, $right->constant));
                    } catch (TlaEvaluationError) {
                        // An error for when it is evaluated.
                    }
                }
                $variable = $this->variable('t');
                if ($expr->operator !== '\cup') {
                    $this->askSet($right);
                }
                $this->mark();
                $this->emit("{$variable} = Compiler::setOperation({$this->constant($expr->operator)}, {$this->box($left)}, {$this->box($right)});");
                $isEnum = static fn (Piece $piece): bool => $piece->kind === Piece::RANGE || $piece->class === EnumSetValue::class;
                return Piece::value($variable, $isEnum($left) && $isEnum($right) ? EnumSetValue::class : SetValue::class);
            });
        }
        if (in_array($expr->operator, ['~>', '-+->', '\cdot'], true)) {
            return $this->leave($expr, $scope, $env);
        }
        return $this->symbol($expr->operator, [$expr->left, $expr->right], $expr, $scope, $env);
    }

    /** @param array<string, Local> $env */
    private function unary(Unary $expr, Scope $scope, array $env): Piece
    {
        switch ($expr->operator) {
            case 'SUBSET':
                $set = $this->set($expr->operand, $scope, $env);
                if ($set->constant instanceof SetValue) {
                    return $this->known(new PowerSetValue($set->constant));
                }
                return $this->hold(Piece::value("new PowerSetValue({$this->box($set)})", PowerSetValue::class));
            case 'UNION':
                $set = $this->set($expr->operand, $scope, $env);
                return $this->hold(Piece::value("new UnionSetValue({$this->box($set)})", UnionSetValue::class));
            case 'DOMAIN':
                $function = $this->hold($this->value($expr->operand, $scope, $env));
                if ($function->constant instanceof FunctionLike && $function->constant->getDomain()->isFinite()) {
                    return $this->known($function->constant->getDomain());
                }
                if ($function->class === TupleValue::class) {
                    return $this->hold(Piece::range('1', "count({$function->code}->elements)"));
                }
                $variable = $this->variable('t');
                $this->mark();
                $this->emit("{$variable} = Runtime::domain({$this->box($function)}, {$this->constant($expr->span)});");
                return Piece::value($variable, SetValue::class);
            case '[]':
            case '<>':
                return $this->leave($expr, $scope, $env);
        }
        return $this->symbol($expr->operator, [$expr->operand], $expr, $scope, $env);
    }

    /**
     * @param list<Expr> $operands
     * @param array<string, Local> $env
     */
    private function symbol(string $symbol, array $operands, Expr $expr, Scope $scope, array $env): Piece
    {
        if (isset($env[$symbol])) {
            return $this->local(new OpApply($symbol, $operands, [], $expr->span), $env[$symbol], $scope, $env);
        }
        $entry = $scope->entries[$symbol] ?? null;
        return $entry === null ? $this->leave($expr, $scope, $env) : $this->entry($symbol, $entry, $operands, $scope, $env, $expr->span);
    }

    /** @param array<string, Local> $env */
    private function map(SetMap $expr, Scope $scope, array $env): Piece
    {
        $sets = array_map(fn (Bound $bound) => $this->boundSet($bound, $scope, $env, true), $expr->bounds);
        $elements = $this->variable('t');
        $this->emit("{$elements} = [];");
        $this->at($expr->span, function () use ($expr, $sets, $scope, $env, $elements): void {
            $this->loops($expr->bounds, $sets, $env, function (array $env) use ($expr, $scope, $elements): void {
                $this->emit("{$elements}[] = {$this->box($this->value($expr->element, $scope, $env))};");
            });
            $this->mark();
        });
        $variable = $this->variable('t');
        $this->emit("{$variable} = Values::makeSet({$elements});");
        return Piece::value($variable, EnumSetValue::class);
    }

    /** @param array<string, Local> $env */
    private function choose(Choose $expr, Scope $scope, array $env): Piece
    {
        $set = $this->boundSet($expr->bound, $scope, $env, true);
        $found = $this->variable('t');
        $this->emit("{$found} = null;");
        $class = null;
        $isInt = false;
        $this->at($expr->span, function () use ($expr, $set, $scope, $env, $found, &$class, &$isInt): void {
            $this->maybe(function () use ($expr, $set, $scope, $env, $found, &$class, &$isInt): void {
                $element = $this->loop($set);
                $isInt = $element->kind === Piece::INT;
                $class = $element->class;
                $inner = $this->bindElement($expr->bound, $expr->bound->names[0], $element, $env);
                $condition = $this->bool($expr->body, $scope, $inner);
                $this->emit("if ({$condition}) {");
                $this->emit("{$found} = " . ($expr->bound->isTuple ? "Values::canonical({$this->box($element)})" : $element->code) . ';');
                $this->emit('break;');
                $this->emit('}');
            });
            $this->emit('}');
        });
        $this->emit("if ({$found} === null) {");
        $this->fail(new TlaEvaluationError('Attempted to compute the value of an expression of the form CHOOSE x \in S: P, but no element of S satisfied P.', $expr->span));
        $this->emit('}');
        return $isInt && !$expr->bound->isTuple ? Piece::int($found) : Piece::value($found, $expr->bound->isTuple ? null : $class);
    }

    /** @param array<string, Local> $env */
    private function filter(SetFilter $expr, Scope $scope, array $env): Piece
    {
        $saved = $this->code;
        $read = $this->read;
        $set = $this->boundSet($expr->bound, $scope, $env, false);
        $isFinite = $set->kind === Piece::RANGE || $set->class === EnumSetValue::class || ($set->constant instanceof SetValue && $set->constant->isFinite());
        if (!$isFinite && $this->analysis->hasEffects($scope)) {
            // The closure for infinite sets evaluates the set once more.
            [$this->code, $this->read] = [$saved, $read];
            return $this->leave($expr, $scope, $env);
        }
        $result = $this->variable('t');
        if (!$isFinite) {
            $this->emit("if (!{$set->code} instanceof EnumSetValue && !{$set->code}->isFinite()) {");
            $lazy = $this->maybe(fn () => $this->leave($expr, $scope, $env));
            $this->emit("{$result} = {$lazy->code};");
            $this->emit('} else {');
        }
        $elements = $this->variable('t');
        $this->emit("{$elements} = [];");
        $this->at($expr->span, function () use ($expr, $set, $scope, $env, $elements): void {
            $this->maybe(function () use ($expr, $set, $scope, $env, $elements): void {
                $element = $this->loop($set);
                $condition = $this->bool($expr->predicate, $scope, $this->bindElement($expr->bound, $expr->bound->names[0], $element, $env));
                $this->emit("if ({$condition}) {");
                $this->emit("{$elements}[] = {$this->box($element)};");
                $this->emit('}');
            });
            $this->emit('}');
        });
        $this->emit("{$result} = new EnumSetValue({$elements});");
        if (!$isFinite) {
            $this->emit('}');
        }
        return Piece::value($result, $isFinite ? EnumSetValue::class : SetValue::class);
    }

    /** @param array<string, Local> $env */
    private function function(FunctionCtor $expr, Scope $scope, array $env): Piece
    {
        $saved = $this->code;
        $read = $this->read;
        $sets = array_map(fn (Bound $bound) => $this->boundSet($bound, $scope, $env, false), $expr->bounds);
        $binders = [];
        foreach ($expr->bounds as $position => $bound) {
            array_push($binders, ...array_fill(0, $bound->isTuple ? 1 : count($bound->names), $sets[$position]));
        }
        $isSingle = count($binders) === 1;
        $isKnown = array_filter($binders, static fn (Piece $set) => $set->constant === null) === [];
        /** @var SetValue|null $known */
        $known = $isKnown ? ($isSingle ? $binders[0]->constant : new ProductSetValue(array_map(static fn (Piece $set) => $set->constant, $binders))) : null;
        if (!self::isListed($known)) {
            $known = null;
        }
        $isFinite = $known !== null || array_filter($sets, static fn (Piece $set) => $set->kind !== Piece::RANGE && $set->class !== EnumSetValue::class) === [];
        if (!$isFinite && $this->analysis->hasEffects($scope)) {
            // The closure for infinite sets evaluates them once more.
            [$this->code, $this->read] = [$saved, $read];
            return $this->leave($expr, $scope, $env);
        }
        $result = $this->variable('t');
        if (!$isFinite) {
            $test = implode(' && ', array_map(static fn (Piece $set) => $set->kind === Piece::RANGE ? 'true' : "({$set->code} instanceof EnumSetValue || {$set->code}->isFinite())", $sets));
            $this->emit("if (!({$test})) {");
            $lazy = $this->maybe(fn () => $this->leave($expr, $scope, $env));
            $this->emit("{$result} = {$lazy->code};");
            $this->emit('} else {');
        }
        $class = null;
        $this->at($expr->span, function () use ($expr, $sets, $binders, $isSingle, $known, $scope, $env, $result, &$class): void {
            $elements = null;
            $isTuple = $isSingle && $binders[0]->kind === Piece::RANGE && $binders[0]->code === '1';
            if ($known === null && !$isTuple) {
                $elements = $this->variable('t');
                $this->mark();
                $this->emit("{$elements} = " . ($isSingle
                    ? "({$this->box($binders[0])})"
                    : '(new ProductSetValue([' . implode(', ', array_map($this->box(...), $binders)) . ']))') . '->getElements();');
                if ($isSingle) {
                    $sets = [Piece::value("(new EnumSetValue({$elements}))", EnumSetValue::class)];
                }
            }
            $values = $this->variable('t');
            $this->emit("{$values} = [];");
            $this->loops($expr->bounds, $sets, $env, function (array $env) use ($expr, $scope, $values): void {
                $this->emit("{$values}[] = {$this->box($this->value($expr->body, $scope, $env))};");
            });
            if ($isTuple) {
                $class = TupleValue::class;
                $this->emit("{$result} = new TupleValue({$values});");
                return;
            }
            if ($known === null) {
                $this->mark();
                $this->emit("{$result} = Runtime::func({$elements}, {$values});");
                return;
            }
            // The domain is always the same: only the values change.
            $list = $known->getElements();
            $like = Values::makeFunction($list, $list, isSorted: true);
            $names = $like instanceof RecordValue ? array_keys($like->fields) : [];
            if ($like instanceof TupleValue) {
                $class = TupleValue::class;
                $this->emit("{$result} = new TupleValue({$values});");
            } elseif ($like instanceof FunctionValue) {
                $class = FunctionValue::class;
                $index = array_flip(array_map(static fn (Value $element) => $element->getKey(), $list));
                $this->emit("{$result} = new FunctionValue({$this->constant($list)}, {$values}, {$this->constant($index)});");
            } elseif ($names === array_map(static fn (StringValue $element) => $element->value, $list)) {
                $class = RecordValue::class;
                $this->emit("{$result} = new RecordValue(array_combine({$this->constant($names)}, {$values}), true);");
            } else {
                $this->emit("{$result} = Runtime::func({$this->constant($list)}, {$values});");
            }
        });
        if (!$isFinite) {
            $this->emit('}');
        }
        return Piece::value($result, $isFinite ? $class : null);
    }

    // Booleans

    /**
     * PHP for an expression that must be a boolean: a PHP bool, that does nothing and cannot fail.
     *
     * @param array<string, Local> $env
     */
    protected function bool(Expr $expr, Scope $scope, array $env): string
    {
        $piece = $this->value($expr, $scope, $env);
        if ($piece->kind === Piece::BOOL) {
            return $piece->code;
        }
        $piece = $this->hold($piece);
        $variable = $this->variable('b');
        $this->emit("{$variable} = {$this->box($piece)} === \$c[0] || \$e->toBool({$this->box($piece)}, {$this->constant($expr)});");
        return $variable;
    }

    /** @param array<string, Local> $env */
    private function writeBool(Expr $expr, Scope $scope, array $env): string
    {
        switch ($expr::class) {
            case BoolLiteral::class:
                return $expr->value ? 'true' : 'false';
            case Junction::class:
                return $this->junction($expr->operator === '/\\', array_map(fn (Expr $item) => fn () => $this->bool($item, $scope, $env), $expr->items));
            case Quantified::class:
                return $this->quantified($expr, $scope, $env);
            case Unary::class:
                if ($expr->operator === '~') {
                    return "!({$this->bool($expr->operand, $scope, $env)})";
                }
                return $expr->operator === 'UNCHANGED' && !$this->isNext
                    ? $this->unchanged($expr->operand, $scope, $env, $expr->span)
                    : $this->leaveBool($expr, $scope, $env);
            case BoxAction::class:
                return $this->isNext ? $this->leaveBool($expr, $scope, $env) : $this->junction(false, [
                    fn () => $this->bool($expr->action, $scope, $env),
                    fn () => $this->unchanged($expr->subscript, $scope, $env, $expr->span),
                ]);
            case AngleAction::class:
                return $this->isNext ? $this->leaveBool($expr, $scope, $env) : $this->junction(true, [
                    fn () => $this->bool($expr->action, $scope, $env),
                    fn () => '!(' . $this->unchanged($expr->subscript, $scope, $env, $expr->span) . ')',
                ]);
        }
        /** @var Binary $expr */
        $left = fn () => $this->bool($expr->left, $scope, $env);
        $right = fn () => $this->bool($expr->right, $scope, $env);
        switch ($expr->operator) {
            case '/\\':
                return $this->junction(true, [$left, $right]);
            case '\/':
                return $this->junction(false, [$left, $right]);
            case '=>':
                return $this->junction(false, [static fn () => "!({$left()})", $right]);
            case '<=>':
                $first = $this->hold(Piece::bool($left()));
                return "({$first->code} === ({$right()}))";
            case '=':
            case '/=':
                return $this->at($expr->span, function () use ($expr, $scope, $env): string {
                    $a = $this->hold($this->value($expr->left, $scope, $env));
                    $b = $this->hold($this->value($expr->right, $scope, $env));
                    $code = $this->equal($a, $b);
                    return $expr->operator === '=' ? $code : "!({$code})";
                });
            case '\in':
            case '\notin':
                return $this->at($expr->span, function () use ($expr, $scope, $env): string {
                    $element = $this->hold($this->value($expr->left, $scope, $env));
                    $code = $this->member($element, $this->set($expr->right, $scope, $env));
                    return $expr->operator === '\in' ? $code : "!({$code})";
                });
            case '\subseteq':
                return $this->at($expr->span, function () use ($expr, $scope, $env): string {
                    $a = $this->set($expr->left, $scope, $env);
                    $b = $this->set($expr->right, $scope, $env);
                    $variable = $this->variable('b');
                    $this->askSet($b);
                    $this->mark();
                    $this->emit("{$variable} = Runtime::isSubset({$this->box($a)}, {$this->box($b)});");
                    return $variable;
                });
        }
        // <, >, <=, >=
        $a = $this->hold($this->value($expr->left, $scope, $env));
        $b = $this->hold($this->value($expr->right, $scope, $env));
        [$x, $y] = [self::int($a), self::int($b)];
        $isInt = implode(' && ', array_filter([self::intTest($a), self::intTest($b)]));
        if ($x !== null && $y !== null && $isInt === '') {
            return "({$x} {$expr->operator} {$y})";
        }
        $builtin = $this->constant(StandardModules::get('Naturals')[$expr->operator]);
        $slow = "\$e->toBool(\$e->callEntry({$this->constant($expr->operator)}, {$builtin}, [{$this->box($a)}, {$this->box($b)}], {$this->constant($expr->span)}))";
        $variable = $this->variable('b');
        $this->emit("{$variable} = " . ($x !== null && $y !== null ? "{$isInt} ? {$x} {$expr->operator} {$y} : {$slow};" : "{$slow};"));
        return $variable;
    }

    /** @param array<string, Local> $env */
    private function leaveBool(Expr $expr, Scope $scope, array $env): string
    {
        return "({$this->leave($expr, $scope, $env)->code} === \$c[0])";
    }

    /**
     * Whether all of some conditions hold, or one of them, evaluating no more than needed.
     *
     * @param list<\Closure(): string> $items
     */
    protected function junction(bool $isConjunction, array $items): string
    {
        $written = [];
        $this->maybe(function () use ($items, &$written): void {
            foreach ($items as $index => $item) {
                $written[] = $this->capture($item);
                if ($index === 0) {
                    $first = $this->read;
                }
            }
            $this->read = $first;
        });
        $operator = $isConjunction ? ' && ' : ' || ';
        // The first is always evaluated.
        $this->code .= $written[0][0];
        $rest = array_slice($written, 1);
        if (array_filter($rest, static fn (array $item) => $item[0] !== '') === []) {
            return '(' . implode($operator, array_column($written, 1)) . ')';
        }
        $variable = $this->variable('b');
        $this->emit("{$variable} = " . ($isConjunction ? 'false;' : 'true;'));
        $this->emit('do {');
        $pending = [$written[0][1]];
        foreach ($rest as [$code, $condition]) {
            if ($code !== '') {
                $all = implode($operator, $pending);
                $this->emit($isConjunction ? "if (!({$all})) {" : "if ({$all}) {");
                $this->emit('break;');
                $this->emit('}');
                $this->code .= $code;
                $pending = [];
            }
            $pending[] = $condition;
        }
        $this->emit("{$variable} = " . implode($operator, $pending) . ';');
        $this->emit('} while (false);');
        return $variable;
    }

    /** @param array<string, Local> $env */
    private function quantified(Quantified $expr, Scope $scope, array $env): string
    {
        $isForAll = $expr->quantifier === '\A';
        $isSingle = count($expr->bounds) === 1 && ($expr->bounds[0]->isTuple || count($expr->bounds[0]->names) === 1);
        $sets = fn () => array_map(fn (Bound $bound) => $this->boundSet($bound, $scope, $env, true), $expr->bounds);
        // As in Compiler, where only the set of a single name is evaluated inside the `try`.
        $sets = $isSingle && !$expr->bounds[0]->isTuple ? $this->at($expr->span, $sets) : $sets();
        $variable = $this->variable('b');
        $this->emit("{$variable} = " . ($isForAll ? 'true;' : 'false;'));
        $this->at($expr->span, function () use ($expr, $sets, $scope, $env, $isForAll, $variable): void {
            $this->loops($expr->bounds, $sets, $env, function (array $env, int $loops) use ($expr, $scope, $isForAll, $variable): void {
                $condition = $this->bool($expr->body, $scope, $env);
                $this->emit($isForAll ? "if (!({$condition})) {" : "if ({$condition}) {");
                $this->emit("{$variable} = " . ($isForAll ? 'false;' : 'true;'));
                $this->emit("break {$loops};");
                $this->emit('}');
            });
        });
        return $variable;
    }

    /** `=`, whose two sides were evaluated. */
    protected function equal(Piece $a, Piece $b): string
    {
        if ($a->kind === $b->kind && ($a->kind === Piece::INT || $a->kind === Piece::BOOL)) {
            return "({$a->code} === {$b->code})";
        }
        if ($b->kind === Piece::VALUE && $b->constant === null && ($a->kind !== Piece::VALUE || $a->constant !== null)) {
            [$a, $b] = [$b, $a];
            $isSwapped = true;
        }
        // Now `a` is what is least known.
        $fast = null;
        if ($a->kind === Piece::VALUE && $a->class === null) {
            $constant = $b->constant;
            $fast = match (true) {
                $b->kind === Piece::INT => ["{$a->code} instanceof IntValue", "{$a->code}->value === {$b->code}"],
                $b->class === IntValue::class => ["{$a->code} instanceof IntValue", "{$a->code}->value === {$b->code}->value"],
                $constant instanceof StringValue => ["{$a->code} instanceof StringValue", "{$a->code}->value === {$b->code}->value"],
                $constant instanceof ModelValue && $constant->type === null => ["{$a->code} instanceof ModelValue && {$a->code}->type === null", "{$a->code}->name === {$b->code}->name"],
                $constant instanceof EnumSetValue && $constant->size() === 0 => ["{$a->code} instanceof EnumSetValue", "{$a->code}->size() === 0"],
                $constant instanceof TupleValue && $constant->elements === [] => ["{$a->code} instanceof TupleValue", "{$a->code}->elements === []"],
                default => null,
            };
        }
        $variable = $this->variable('b');
        if ($fast !== null) {
            $this->emit("if ({$fast[0]}) {");
            $this->emit("{$variable} = {$fast[1]};");
            $this->emit('} else {');
        }
        $this->mark();
        [$left, $right] = isset($isSwapped) ? [$b, $a] : [$a, $b];
        $this->emit("{$variable} = Values::equals({$this->box($left)}, {$this->box($right)});");
        if ($fast !== null) {
            $this->emit('}');
        }
        return $variable;
    }

    /** `\in`, whose two sides were evaluated. */
    protected function member(Piece $element, Piece $set): string
    {
        $int = self::int($element);
        $test = self::intTest($element);
        $fast = null;
        if ($int !== null && $set->kind === Piece::RANGE) {
            $fast = "({$int} >= {$set->code} && {$int} <= {$set->high})";
        } elseif ($int !== null && $set->constant instanceof InfiniteSetValue && $set->constant->name !== 'STRING') {
            $fast = $set->constant->name === 'Nat' ? "({$int} >= 0)" : 'true';
        } elseif ($element->kind === Piece::INT && $set->constant instanceof EnumSetValue) {
            $elements = $set->constant->getElements();
            if (array_filter($elements, static fn (Value $one) => !$one instanceof IntValue) === []) {
                return "isset({$this->constant(array_fill_keys(array_map(static fn (IntValue $one) => $one->value, $elements), true))}[{$int}])";
            }
        } elseif ($element->kind === Piece::BOOL && $set->constant?->getKey() === '{FT}') {
            return 'true';
        }
        if ($fast !== null && $test === '') {
            return $fast;
        }
        $variable = $this->variable('b');
        $this->askSet($set);
        if ($fast !== null) {
            $this->emit("if ({$test}) {");
            $this->emit("{$variable} = {$fast};");
            $this->emit('} else {');
        }
        $this->mark();
        $this->emit("{$variable} = ({$this->box($set)})->contains({$this->box($element)});");
        if ($fast !== null) {
            $this->emit('}');
        }
        return $variable;
    }

    /** Before asking a set for a member: one such as `{n \in Nat : P(n)}` then evaluates its predicate. */
    private function askSet(Piece $set): void
    {
        if ($set->kind === Piece::VALUE && $set->constant === null && $set->class !== EnumSetValue::class) {
            $this->goOutward();
        }
    }

    /**
     * Whether an expression has the same value in both states, as Compiler::compileUnchanged.
     *
     * @param array<string, Local> $env
     */
    protected function unchanged(Expr $expr, Scope $scope, array $env, Span $span): string
    {
        return $this->at($span, function () use ($expr, $scope, $env): string {
            $next = $this->hold($this->primed($expr, $scope, $env));
            $now = $this->hold($this->value($expr, $scope, $env));
            return $this->equal($next, $now);
        });
    }
}
