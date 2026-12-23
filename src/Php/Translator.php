<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar;
use TlaPhp\Php\Run\Objects\Domains;
use TlaPhp\Value\IntValue;

/**
 * Turns a PHP class into a TLA+ specification: its properties are the
 * variables, its constructor gives the initial states, and its public methods
 * that change properties are the actions.
 *
 * A call that throws keeps the changes made before the exception, as in PHP.
 * When there are none, the call is not enabled, so it adds no state.
 */
final class Translator
{
    private readonly Names $names;
    private readonly Compiler $compiler;
    /** @var list<PhpSourceError> */
    private array $errors = [];
    /** @var array<string, string> TLA+ variables by property */
    private array $variables = [];
    /** @var array<string, array{string, ClassInfo}> sets of the cases of enums: name of the operator, enum */
    private array $enums = [];
    /** @var array<string, Check> */
    private array $checks = [];

    private function __construct(private readonly ClassInfo $class, private readonly SourceReader $sources)
    {
        $this->names = new Names();
        $this->compiler = new Compiler($sources, $this->names);
        $this->errors = $class->errors;
    }

    /** @throws TranslationFailure when anything in the class has no exact translation */
    public static function translate(string $file, ?string $className = null): Translation
    {
        $sources = new SourceReader();
        try {
            $class = $sources->readMain($file, $className);
        } catch (PhpSourceError $error) {
            throw new TranslationFailure([$error]);
        }
        return (new self($class, $sources))->run();
    }

    private function run(): Translation
    {
        $class = $this->class;
        $module = $this->names->addGlobal($class->shortName);
        foreach ($class->properties as $name => $property) {
            $this->variables[$name] = $this->names->addGlobal($name);
        }
        $this->failOnErrors();
        if ($class->properties === []) {
            throw new TranslationFailure([new PhpSourceError("{$class->shortName} has no properties, so it has no state to check", $class->file, $class->line)]);
        }

        $constructor = $class->getMethod('__construct');
        $init = $this->attempt(fn () => $this->initialStates($constructor));
        $skipped = [];
        $definitions = [];
        $actions = [];
        $next = [];
        $fairness = [];
        $invariants = [];
        $constraints = [];
        $temporal = [];
        $steps = [];
        foreach ($class->methods as $method) {
            if ($method === $constructor) {
                continue;
            }
            if ($method->has('Ignore')) {
                $skipped[] = "{$method->getLabel()} has #[Ignore]" . $this->getReason($method);
                continue;
            }
            foreach (['View', 'Refines'] as $attribute) {
                if ($method->has($attribute)) {
                    $this->errors[] = new PhpSourceError("#[{$attribute}] on {$method->getLabel()} needs its code to be run", $class->file, $method->getLine());
                    continue 2;
                }
            }
            if ($method->has('Always')) {
                $name = $this->names->addGlobal($method->name);
                $text = $this->attempt(fn () => $this->step($method, $name));
                $operator = $this->names->addGlobal("{$name}_always");
                $definitions[] = "{$text}\n\n{$operator} == [][{$name}]_vars";
                $steps[] = $operator;
                $this->checks[$operator] = new Check($method->getLabel(), $class->file, $method->getLine(), isStep: true);
                continue;
            }
            if ($method->has('Invariant') || $method->has('Constraint') || $method->has('Eventually')) {
                $name = $this->names->addGlobal($method->name);
                $text = $this->attempt(fn () => $this->predicate($method, $name));
                if ($text === null) {
                    continue;
                }
                $definitions[] = $text;
                if ($method->has('Invariant')) {
                    $invariants[] = $name;
                    $this->checks[$name] = new Check($method->getLabel(), $class->file, $method->getLine());
                }
                if ($method->has('Constraint')) {
                    $constraints[] = $name;
                }
                if ($method->has('Eventually')) {
                    $temporal[$name] = $method;
                }
                continue;
            }
            if (!$method->node->isPublic()) {
                continue;
            }
            if ($method->node->isStatic()) {
                $skipped[] = "{$method->getLabel()} is static";
                continue;
            }
            $name = $this->names->addGlobal($method->name);
            $result = $this->attempt(fn () => $this->action($method, $name));
            if ($result === null) {
                continue;
            }
            [$action, $text] = $result;
            if (!$action->changes && $method->has('Fair')) {
                $this->errors[] = new PhpSourceError("{$method->getLabel()} changes nothing, so #[Fair] has no meaning on it", $class->file, $method->getLine());
                continue;
            }
            if ($text === null) {
                continue;
            }
            $definitions[] = $text;
            $actions[$name] = $action;
            $call = $this->quantify($action, $name);
            $next[] = $call;
            if ($method->has('Fair')) {
                $strong = $method->attributes['Fair']['strong'] ?? $method->attributes['Fair'][0] ?? null;
                $isStrong = $strong !== null && $this->attempt(fn () => $this->compiler->constant($strong, $class)->text) === 'TRUE';
                $fairness[] = ($isStrong ? 'SF' : 'WF') . "_vars({$call})";
            }
        }
        $claims = [];
        foreach ($class->properties as $name => $property) {
            $claim = $this->attempt(fn () => $this->claim($property->type, $this->variables[$name], $property));
            if ($claim !== null && $claim !== '') {
                $operator = $this->names->addGlobal("{$name}_type");
                $claims[] = "\\* The PHPDoc of \${$name}, line {$property->line}: {$property->type}\n{$operator} == {$claim}";
                $invariants[] = $operator;
                $this->checks[$operator] = new Check("the PHPDoc type of {$class->shortName}::\${$name}, {$property->type}", $class->file, $property->line);
            }
        }
        $properties = $steps;
        foreach ($temporal as $name => $method) {
            $after = $method->attributes['Eventually']['after'] ?? $method->attributes['Eventually'][0] ?? null;
            $formula = "<>{$name}";
            if ($after !== null) {
                $target = $after instanceof Scalar\String_ ? $class->getMethod($after->value) : null;
                $from = $target === null ? false : array_search($target, $temporal, true);
                if ($target !== null && $from === false) {
                    $from = $this->names->addGlobal($target->name);
                    $text = $this->attempt(fn () => $this->predicate($target, (string) $from));
                    $claims[] = $text ?? '';
                }
                if ($from === false) {
                    $this->errors[] = new PhpSourceError('#[Eventually] needs the name of a method of this class in `after`', $class->file, $method->getLine());
                }
                $formula = "{$from} ~> {$name}";
            }
            $operator = $this->names->addGlobal("{$name}_eventually");
            $claims[] = "{$operator} == {$formula}";
            $properties[] = $operator;
            $this->checks[$operator] = new Check("#[Eventually] of {$method->getLabel()}", $class->file, $method->getLine(), true);
        }
        $this->attempt(function (): void {
            $this->compiler->checkStrings();
        });
        $enums = $this->attempt(fn () => $this->defineEnums()) ?? [];
        $this->failOnErrors();
        [$constructorAction, $initText] = $init ?? throw new \LogicException('No initial states');

        $variables = array_values($this->variables);
        $text = [
            "\\* Generated by `tla php` from " . basename($class->file) . ". Edit the PHP and generate it again.\nEXTENDS Integers, Sequences, FiniteSets, TLC",
            "\\* PHP's null: a model value, different from every other value.\nCONSTANT null",
            'VARIABLES ' . implode(', ', $variables),
            'vars == ' . Tla::tuple($variables),
            ...$enums,
            ...array_map(static fn (string $helper) => Tla::HELPERS[$helper][1], array_keys($this->compiler->helpers)),
            $initText,
            ...$definitions,
            $next === [] ? 'Next == UNCHANGED vars' : "Next ==\n    \\/ " . implode("\n    \\/ ", $next),
            'Spec == ' . ($fairness === [] ? 'Init /\ [][Next]_vars' : "\n    /\\ Init\n    /\\ [][Next]_vars\n    /\\ " . implode("\n    /\\ ", $fairness)),
            ...array_filter($claims),
        ];
        $config = ["\\* Generated by `tla php`", 'CONSTANT null = null', 'SPECIFICATION Spec'];
        foreach (['INVARIANT' => $invariants, 'CONSTRAINT' => $constraints, 'PROPERTY' => $properties] as $keyword => $names) {
            foreach ($names as $name) {
                $config[] = "{$keyword} {$name}";
            }
        }
        $config[] = "\\* Any method may be called at any time, so an object never deadlocks.\nCHECK_DEADLOCK FALSE";

        $notes = [...$this->sources->notes, ...$this->compiler->notes];
        foreach ($class->properties as $property) {
            if ($property->isWritable) {
                $notes[] = "{$class->file}:{$property->line}: \${$property->name} is public, and changes made from outside the class are not modelled";
            }
        }
        if ($invariants === [] && $properties === []) {
            $notes[] = "{$class->file}:{$class->line}: {$class->shortName} has nothing to check; mark a boolean method with #[Invariant]";
        }
        return new Translation(
            $class,
            $module,
            "---- MODULE {$module} ----\n" . implode("\n\n", $text) . "\n\n====\n",
            implode("\n", $config) . "\n",
            array_combine($variables, array_values($class->properties)),
            $actions,
            $this->checks,
            $constructorAction,
            $skipped,
            array_values(array_unique($notes)),
            $constraints !== [],
            $this->firstState,
            $constraints,
            $this->neverFinished,
        );
    }

    private function attempt(\Closure $do): mixed
    {
        try {
            return $do();
        } catch (PhpSourceError $error) {
            if (!in_array($error->getMessage(), array_map(static fn (PhpSourceError $known) => $known->getMessage(), $this->errors), true)) {
                $this->errors[] = $error;
            }
            return null;
        }
    }

    private function failOnErrors(): void
    {
        if ($this->errors !== []) {
            usort($this->errors, static fn (PhpSourceError $a, PhpSourceError $b) => [$a->phpFile, $a->phpLine] <=> [$b->phpFile, $b->phpLine]);
            throw new TranslationFailure($this->errors);
        }
    }

    private function getReason(MethodInfo $method): string
    {
        $reason = $method->attributes['Ignore']['reason'] ?? $method->attributes['Ignore'][0] ?? null;
        return $reason instanceof Scalar\String_ ? ": {$reason->value}" : '';
    }

    /** The variables as the properties of the object before a call. */
    private function currentState(): Env
    {
        $properties = [];
        foreach ($this->class->properties as $name => $property) {
            $text = $this->variables[$name];
            $properties[$name] = new Term($text, $property->type, [$text => true], [$text => false]);
        }
        return new Env([], $properties);
    }

    // The constructor

    /** The properties of a new object, as a tuple, when there is no constructor. */
    private ?string $firstState = null;

    /** @return array{?Action, string} the constructor as an action, and the definition of Init */
    private function initialStates(?MethodInfo $constructor): array
    {
        $properties = [];
        foreach ($this->class->properties as $name => $property) {
            if ($property->default !== null) {
                $properties[$name] = $this->compiler->constantOf($property->default, $property->type, $this->class, "The property \${$name}");
            }
        }
        $env = new Env([], $properties);
        if ($constructor === null) {
            $this->firstState = Tla::tuple(array_map(static fn (string $name) => $properties[$name]->text ?? '"uninitialized"', array_keys($this->variables)));
            return [null, "Init ==\n    " . Tree::leaf($this->assignAll($env, $this->class->line))->toText('    ')];
        }
        if (!$constructor->node->isPublic()) {
            throw new PhpSourceError('The constructor is not public, so the translation cannot tell how objects are made', $this->class->file, $constructor->getLine());
        }
        $missing = null;
        [$locals, $names, $domains] = $this->parameters($constructor, $missing);
        if ($missing !== null) {
            throw $missing;
        }
        $start = static function (Env $env) use ($constructor, $locals): Env {
            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->isPromoted) {
                    $env = $env->withProperty($parameter->name, $locals[$parameter->name]);
                }
            }
            return $env->withLocals($locals);
        };
        $end = $constructor->node->getEndLine();
        $tree = $this->compiler->compile(
            $constructor,
            $start($env),
            fn (?Term $_term, Env $env) => Tree::leaf($this->assignAll($env, $end)),
            fn (string $class, Env $_env, int $line, string $file) => Tree::leaf($this->failure($constructor, $class, $line, $file) ?? "FALSE (* throws {$class}, line {$line} *)"),
        );
        $body = $this->comment($constructor) . 'Init ==';
        $indent = '    ';
        foreach ($names as $index => $name) {
            $body .= "\n{$indent}\\E {$name} \\in {$domains[$index]} :";
            $indent .= '    ';
        }
        $body .= "\n{$indent}" . $tree->toText($indent);
        $outcome = $this->outcome($constructor, $start($env));
        return [new Action($constructor, $names, $domains, $outcome), $body];
    }

    /** `x = ...` for every variable; every property must have a value by now. */
    private function assignAll(Env $env, int $line): string
    {
        $lines = [];
        foreach ($this->variables as $name => $variable) {
            $term = $env->properties[$name] ?? throw new PhpSourceError("The property \${$name} is not initialized on every path of the constructor", $this->class->file, $line);
            $lines[] = "{$variable} = " . Tla::rightSide($term->text);
        }
        return count($lines) === 1 ? $lines[0] : '/\ ' . implode("\n/\\ ", $lines);
    }

    // Methods

    /** @var list<string> methods that throw whatever happens, and change nothing */
    private array $neverFinished = [];

    /** What stops the checker when an exception that is a bug leaves a method; null for one that is an answer. */
    private function failure(MethodInfo $method, string $class, int $line, string $file): ?string
    {
        $name = explode('::', $class)[0];
        $throws = Throws::read($method->node->getDocComment()?->getText(), fn (string $name) => $this->sources->resolveName($name, $method->class->file));
        $why = $throws->judge(fn (string $wanted) => $this->sources->isA($name, $wanted, $file));
        return $why === null ? null : 'Assert(FALSE, ' . Tla::string(basename($file) . ":{$line}: " . "{$method->getLabel()} throws {$class}{$why}") . ')';
    }

    /**
     * A method that never changes a property is no action, unless PHP may warn
     * in it: then it is one that is never enabled, but stops the checker there.
     *
     * @return array{Action, ?string} null when it is no action
     */
    private function action(MethodInfo $method, string $name): array
    {
        $state = $this->currentState();
        $missing = null;
        [$locals, $names, $domains] = $this->parameters($method, $missing);
        $changes = $isBug = $returns = false;
        $compile = function (string $same) use ($method, $state, $locals, &$changes, &$isBug, &$returns): Tree {
            return $this->compiler->compile(
                $method,
                $state->withLocals($locals),
                function (?Term $_term, Env $env) use ($state, $same, &$changes, &$returns): Tree {
                    $returns = true;
                    $text = $this->assignChanged($env, $state);
                    $changes = $changes || $text !== null;
                    return Tree::leaf($text ?? $same);
                },
                function (string $class, Env $env, int $line, string $file) use ($method, $state, &$changes, &$isBug): Tree {
                    $bug = $this->failure($method, $class, $line, $file);
                    if ($bug !== null) {
                        $isBug = true;
                        return Tree::leaf($bug);
                    }
                    $text = $this->assignChanged($env, $state);
                    $comment = "(* throws {$class}, line {$line} *)";
                    if ($text === null) {
                        return Tree::leaf("FALSE {$comment}");
                    }
                    $changes = true;
                    $text = str_starts_with($text, '/\ ') ? $text : "/\\ {$text}";
                    return Tree::leaf("{$text}\n/\\ vars' # vars {$comment}");
                },
            );
        };
        $tree = $compile('UNCHANGED vars');
        $isAction = $changes || $isBug || $this->compiler->stops > 0;
        if (!$isAction && !$returns) {
            $this->neverFinished[] = $method->getLabel();
        }
        if ($isAction && $missing !== null) {
            throw $missing;
        }
        if ($isAction && !$changes) {
            $tree = $compile('FALSE');
        }
        $head = $name . ($names === [] ? '' : '(' . implode(', ', $names) . ')');
        $action = new Action($method, $names, $domains, $isAction ? $this->outcome($method, $state->withLocals($locals)) : '', $changes);
        return [$action, $isAction ? $this->comment($method) . "{$head} ==\n    " . $tree->toText('    ') : null];
    }

    /** `x' = ...` for the variables that changed and UNCHANGED for the others, or null when none did. */
    private function assignChanged(Env $env, Env $state): ?string
    {
        $lines = [];
        $unchanged = [];
        foreach ($this->variables as $name => $variable) {
            $text = $env->properties[$name]->text;
            if ($text === $state->properties[$name]->text) {
                $unchanged[] = $variable;
            } else {
                $lines[] = "{$variable}' = " . Tla::rightSide($text);
            }
        }
        if ($lines === []) {
            return null;
        }
        if ($unchanged !== []) {
            $lines[] = 'UNCHANGED ' . (count($unchanged) === 1 ? $unchanged[0] : Tla::tuple($unchanged));
        }
        return count($lines) === 1 ? $lines[0] : '/\ ' . implode("\n/\\ ", $lines);
    }

    /** The result of a call as a value, to tell in a trace what the call returned or threw. */
    private function outcome(MethodInfo $method, Env $env): string
    {
        $after = fn (Env $env) => Tla::tuple(array_map(static fn (string $name) => $env->properties[$name]->text ?? '"uninitialized"', array_keys($this->variables)));
        $file = Tla::string($method->class->file);
        return $this->compiler->compile(
            $method,
            $env,
            static fn (?Term $term, Env $env, int $line) => Tree::leaf('<<"return", ' . ($term->text ?? 'null') . ", {$line}, {$file}, {$after($env)}>>"),
            static fn (string $class, Env $env, int $line, string $file) => Tree::leaf('<<"throw", ' . Tla::string($class) . ", {$line}, " . Tla::string($file) . ", {$after($env)}>>"),
        )->toInline();
    }

    /** A boolean method as a state predicate. */
    private function predicate(MethodInfo $method, string $name): string
    {
        $file = $this->class->file;
        $kind = $method->has('Invariant') ? 'An invariant' : ($method->has('Constraint') ? 'A constraint' : 'A temporal property');
        if ($method->getParameters() !== [] || $method->getReturnType()?->kind !== Kind::Bool || $method->getReturnType()->nullable || $method->node->isStatic()) {
            throw new PhpSourceError("{$kind} must be a method without parameters that returns bool", $file, $method->getLine());
        }
        $state = $this->currentState();
        $tree = $this->compiler->compile(
            $method,
            $state,
            function (?Term $term, Env $env, int $line) use ($state, $kind, $file): Tree {
                if ($this->assignChanged($env, $state) !== null) {
                    throw new PhpSourceError("{$kind} must not change properties", $file, $line);
                }
                return Tree::leaf($term->text ?? 'FALSE');
            },
            static fn (string $class, Env $_env, int $line, string $at) => Tree::leaf('Assert(FALSE, ' . Tla::string(basename($at) . ":{$line}: {$method->getLabel()} throws {$class}") . ')'),
        );
        return $this->comment($method) . "{$name} ==\n    " . $tree->toText('    ');
    }

    /** A rule about steps: `$this` is the object after the call, and the parameter is the object before it. */
    private function step(MethodInfo $method, string $name): string
    {
        $file = $this->class->file;
        $param = $method->node->params[0] ?? null;
        if (count($method->node->params) !== 1 || $param === null || !$param->var instanceof Variable || !is_string($param->var->name) || $method->getReturnType()?->kind !== Kind::Bool || $method->getReturnType()->nullable || $method->node->isStatic()) {
            throw new PhpSourceError("#[Always] needs a method that returns bool, with one parameter: the object before the step", $file, $method->getLine());
        }
        $this->compiler->before = $this->currentState()->properties;
        $after = [];
        foreach ($this->class->properties as $property => $info) {
            $text = "{$this->variables[$property]}'";
            $after[$property] = new Term($text, $info->type, [$text => true], [$text => false]);
        }
        $state = new Env([], $after);
        $tree = $this->compiler->compile(
            $method,
            $state->withLocals([$param->var->name => new Term(Compiler::BEFORE, Type::of(Kind::This))]),
            function (?Term $term, Env $env, int $line) use ($state, $file): Tree {
                if ($this->assignChanged($env, $state) !== null) {
                    throw new PhpSourceError('A rule about steps must not change properties', $file, $line);
                }
                return Tree::leaf($term->text ?? 'FALSE');
            },
            static fn (string $class, Env $_env, int $line, string $at) => Tree::leaf('Assert(FALSE, ' . Tla::string(basename($at) . ":{$line}: {$method->getLabel()} throws {$class}") . ')'),
        );
        return $this->comment($method) . "{$name} ==\n    " . $tree->toText('    ');
    }

    private function comment(MethodInfo $method): string
    {
        return "\\* {$method->getLabel()}, line {$method->getLine()}\n";
    }

    // Parameters and their domains

    /**
     * @param PhpSourceError|null $missing says why there is no domain, for a method that may not need one
     * @return array{array<string, Term>, list<string>, list<string>} the parameters, their names and their domains
     */
    private function parameters(MethodInfo $method, ?PhpSourceError &$missing): array
    {
        $this->names->startDefinition();
        $locals = [];
        $names = [];
        $domains = [];
        foreach ($method->getParameters() as $parameter) {
            $name = $this->names->addLocal($parameter->name);
            try {
                $domains[] = $this->domain($parameter, $method);
                if ($this->leavesDefaultOut($parameter, $method)) {
                    $this->compiler->notes[] = Domains::sayNeverLeftOut($parameter->name, "{$method->class->shortName}::{$method->name}()");
                }
            } catch (PhpSourceError $error) {
                $missing ??= $error;
                $domains[] = '{}';
            }
            $names[] = $name;
            $locals[$parameter->name] = new Term($name, $parameter->type, [$name => true], [$name => false]);
        }
        return [$locals, $names, $domains];
    }

    /** Whether nobody calls it with the default value of a parameter, which a caller that leaves it out does. */
    private function leavesDefaultOut(ParameterInfo $parameter, MethodInfo $method): bool
    {
        if ($parameter->default === null) {
            return false;
        }
        try {
            $write = fn (Expr $value): string => $value instanceof Scalar\String_ ? Tla::string($value->value) : trim($this->compiler->constantOf($value, $parameter->type, $method->class, 'The value')->text, '()');
            $default = $write($parameter->default);
            if ($parameter->values !== null) {
                return !in_array($default, array_map($write, $parameter->values), true);
            }
            [$min, $max] = $parameter->range !== null ? array_map(static fn (Expr $bound) => (int) $write($bound), $parameter->range) : [$parameter->type->min, $parameter->type->max];
        } catch (PhpSourceError) {
            return false; // it is said where the value is needed
        }
        $number = filter_var($default, FILTER_VALIDATE_INT);
        return is_int($number) && $min !== null && $max !== null && ($number < $min || $number > $max);
    }

    private function domain(ParameterInfo $parameter, MethodInfo $method): string
    {
        $file = $method->class->file;
        $type = $parameter->type;
        if ($parameter->values !== null) {
            if ($parameter->values === []) {
                throw new PhpSourceError('#[Values] needs at least one value', $file, $parameter->line);
            }
            $values = array_map(fn ($value) => $this->compiler->constantOf($value, $type, $method->class, "\${$parameter->name}")->text, $parameter->values);
            return '{' . implode(', ', array_unique($values)) . '}';
        }
        if ($parameter->range !== null) {
            if ($type->kind !== Kind::Int) {
                throw new PhpSourceError("#[Range] is for integers, and \${$parameter->name} is {$type}", $file, $parameter->line);
            }
            $bounds = array_map(fn ($bound) => Tla::wrap($this->compiler->constantOf($bound, Type::of(Kind::Int), $method->class, 'The bound')->text), $parameter->range);
            $numbers = array_map(static fn (string $bound) => filter_var(trim($bound, '()'), FILTER_VALIDATE_INT), $bounds);
            if (is_int($numbers[0]) && is_int($numbers[1]) && $numbers[0] > $numbers[1]) {
                // It would be a method that is never called, and said to throw every time.
                throw new PhpSourceError('#[Range] needs two integers, the smaller first', $file, $parameter->line);
            }
            $set = implode('..', $bounds);
        } else {
            $set = $this->domainOf($type, $file, $parameter->line)
                ?? throw new PhpSourceError("\${$parameter->name} is {$type}, which has no finite set of values to try. Use " . match ($type->kind) {
                    Kind::Int => "#[Range(min, max)], #[Values(...)] or `@param int<min, max> \${$parameter->name}`",
                    default => '#[Values(...)]',
                }, $file, $parameter->line);
        }
        return $type->nullable ? "({$set}) \\cup {null}" : $set;
    }

    private function domainOf(Type $type, string $file, int $line): ?string
    {
        if ($type->values !== null) {
            return '{' . implode(', ', array_map(
                fn (int|string $value) => is_int($value) ? $this->bound($value, $file, $line) : ($type->kind === Kind::String ? $this->compiler->addString($value, $file, $line) : Tla::string($value)),
                $type->values,
            )) . '}';
        }
        return match ($type->kind) {
            Kind::Int => $type->min === null || $type->max === null ? null : $this->bound($type->min, $file, $line) . '..' . $this->bound($type->max, $file, $line),
            Kind::Bool => 'BOOLEAN',
            Kind::Enum => $type->enum === null ? null : ($this->enums[$type->enum->name] ??= [$this->names->addGlobal($type->enum->shortName), $type->enum])[0],
            default => null,
        };
    }

    private function bound(int $value, string $file, int $line): string
    {
        if ($value < IntValue::MIN || $value > IntValue::MAX) {
            throw new PhpSourceError("The integer {$value} does not fit in 32 bits, which is all TLC has", $file, $line);
        }
        return $value < 0 ? "({$value})" : (string) $value;
    }

    private function quantify(Action $action, string $name): string
    {
        if ($action->parameters === []) {
            return $name;
        }
        $bounds = array_map(static fn (string $parameter, string $domain) => "{$parameter} \\in {$domain}", $action->parameters, $action->domains);
        return '\E ' . implode(', ', $bounds) . " : {$name}(" . implode(', ', $action->parameters) . ')';
    }

    /** What the PHPDoc of a property promises beyond its kind, or '' when nothing. */
    private function claim(Type $type, string $text, PropertyInfo $property): string
    {
        $file = $this->class->file;
        $claims = [];
        if ($type->values !== null) {
            $claims[] = "{$text} \\in " . $this->domainOf($type->withNullable(false), $file, $property->line);
        }
        if ($type->min !== null && $type->max !== null) {
            $claims[] = "{$text} \\in " . $this->bound($type->min, $file, $property->line) . '..' . $this->bound($type->max, $file, $property->line);
        } elseif ($type->min !== null || $type->max !== null) {
            $claims[] = $type->min !== null
                ? "{$text} >= " . $this->bound($type->min, $file, $property->line)
                : "{$text} <= " . $this->bound((int) $type->max, $file, $property->line);
        }
        if ($type->nonEmpty) {
            $claims[] = $type->kind === Kind::String ? "{$text} # \"\"" : "{$text} # <<>>";
        }
        if ($type->value !== null) {
            $key = $this->names->addGlobal('key');
            $keyClaim = $type->key === null ? '' : $this->claim($type->key, $key, $property);
            $valueClaim = $this->claim($type->value, "{$text}[{$key}]", $property);
            $inner = implode(' /\ ', array_filter([$keyClaim, $valueClaim]));
            if ($inner !== '') {
                $claims[] = "\\A {$key} \\in DOMAIN {$text} : ({$inner})";
            }
        }
        if ($claims === []) {
            return '';
        }
        $all = implode(' /\ ', array_map(static fn (string $claim) => count($claims) > 1 || $type->nullable ? "({$claim})" : $claim, $claims));
        return $type->nullable ? "IF {$text} = null THEN TRUE ELSE {$all}" : $all;
    }

    /** @return list<string> */
    private function defineEnums(): array
    {
        $definitions = [];
        foreach ($this->enums as [$name, $enum]) {
            $definitions[] = "\\* The cases of {$enum->name}\n{$name} == {" . implode(', ', array_map(static fn (string $case) => Tla::string($case), array_keys($enum->cases))) . '}';
        }
        foreach ($this->compiler->enumValues as [$name, $enum]) {
            $definitions[] = "\\* {$enum->name}::\$value\n" . $this->compiler->defineEnumValue($enum, $name);
        }
        return $definitions;
    }
}
