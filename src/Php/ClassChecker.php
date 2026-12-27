<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\CheckResult;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Config\ConfigParser;
use TlaPhp\Error\TlaAssertionError;
use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\Model;
use TlaPhp\Php\Run\Objects\ObjectChecker;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Parser;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionValue;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/** Model checks a translated class and explains the result in PHP. */
final class ClassChecker
{
    /** Combinations of arguments to try when looking for the call that explains an error. */
    private const int MAX_CALLS = 100000;
    /** Calls in a row that make a property grow before it is said to have no end. */
    private const int GROWTH = 100;
    /** Calls to try when looking for one of each method that does not throw. */
    private const int FINISHING = 20_000;
    /** In how many states to compare what methods return with their PHPDoc. */
    private const int COMPARING = 2_000;
    /** How many of them to make only to see whether each changes something. */
    private const int CHANGING = 5_000;

    private readonly Model $model;
    private readonly CheckerOutput $output;
    /** @var array<string, Expr> parsed expressions, by text */
    private array $expressions = [];

    /**
     * @param bool $findStuck whether a state where every call throws is an error
     * @param (\Closure(string): void)|null $onProgress
     */
    public function __construct(
        private readonly Translation $translation,
        private readonly bool $findStuck = false,
        private readonly int $workers = 1,
        private readonly ?\Closure $onProgress = null,
        private readonly ?int $maxSeconds = null,
    ) {
        $file = $translation->moduleName . '.tla';
        $this->output = new CheckerOutput($onProgress);
        $this->model = new Model(
            Parser::parseModule($translation->module, $file),
            ConfigParser::parse($translation->config, $translation->moduleName . '.cfg'),
            [],
            $this->output->add(...),
        );
    }

    public function run(): Report
    {
        $growth = $this->onProgress === null ? null : $this->findGrowth();
        if ($growth !== null && $this->onProgress !== null) {
            ($this->onProgress)($growth);
        }
        $result = (new ModelChecker($this->model, $this->output->add(...), $this->findStuck, $this->workers, options: new CheckOptions(maxSeconds: $this->maxSeconds)))->run();
        $notChecked = [];
        foreach ($this->translation->checks as $check) {
            if ($check->isTemporal && !$this->output->checkedTemporal) {
                $notChecked[] = $check->label;
            }
        }
        if ($result->generated === 0 && $result->exitCode === 0) {
            // TLC finds no error when there is no initial state. Here it means that nothing was checked.
            $result = new CheckResult(255, 0, 0, 0, 0);
            return $this->report($result, 'error', 'The constructor throws with every argument it was given, so there is no object to check', [
                $this->translation->class->file, $this->translation->constructor?->method->getLine() ?? $this->translation->class->line,
            ], null, $notChecked);
        }
        if ($result->exitCode === 2) {
            return $this->report($result, 'incomplete', "Not finished: after {$this->maxSeconds} seconds {$result->distinct} states were found, and {$result->left} of them still had to be looked at. "
                . 'No error was found in the others, which proves nothing about the rest; use fewer values or a #[Constraint], or raise --max-seconds', null, null, $notChecked);
        }
        if ($result->exitCode === 0) {
            [$neverFinished, $idle, $nothingChanged] = $this->findIdle();
            return $this->report($result, 'ok', null, null, null, $notChecked, neverFinished: $neverFinished, moreNotes: [...$idle, ...$this->findBrokenPromises()], nothingChanged: $nothingChanged);
        }

        $steps = $this->readSteps();
        $error = implode("\n", $this->output->errors);
        if (preg_match('/^(?:Invariant|Temporal property|Property|Action property) (\w+) (?:is|was) violated/m', $error, $match) === 1 && isset($this->translation->checks[$match[1]])) {
            $check = $this->translation->checks[$match[1]];
            $problem = match (true) {
                $check->isTemporal => 'Temporal property violated: ',
                $check->isStep => 'Broken by the last step: ',
                default => 'Invariant violated: ',
            } . $check->label;
            return $this->report($result, 'violation', $problem, [$check->file, $check->line], $check, $notChecked, $steps, null, $check->isTemporal || $steps === [] ? [] : $this->findViolated(end($steps)[1], $check));
        }
        if ($result->exitCode === 11) {
            return $this->report($result, 'stuck', 'Stuck: after the last step, every method that could change the object throws', null, null, $notChecked, $steps);
        }
        [$problem, $place] = $this->explain($error);
        return $this->report($result, 'error', $problem, $place, null, $notChecked, $steps, $this->findFailedCall($steps));
    }

    /**
     * @param array{string, int}|null $place
     * @param list<string> $notChecked
     * @param list<array{?Call, array<string, Value>}> $steps
     * @param list<Check> $alsoViolated
     * @param list<string> $neverFinished
     * @param list<string> $moreNotes
     */
    private function report(CheckResult $result, string $status, ?string $problem, ?array $place, ?Check $violated, array $notChecked, array $steps = [], ?Call $failed = null, array $alsoViolated = [], array $neverFinished = [], array $moreNotes = [], bool $nothingChanged = false): Report
    {
        $loopCall = null;
        if ($this->output->loopLabel !== null && $steps !== []) {
            $loopCall = $this->readCall($this->output->loopLabel, end($steps)[1]);
        }
        return new Report($this->translation, $result, $status, $problem, $place, $violated, $steps, $failed, $this->output->loopsTo, $loopCall, $notChecked, $alsoViolated, $neverFinished, $moreNotes, $nothingChanged);
    }

    /**
     * The other invariants that a state violates: the checker stops at the first one.
     *
     * @param array<string, Value> $state
     * @return list<Check>
     */
    private function findViolated(array $state, ?Check $known): array
    {
        $violated = [];
        $this->model->evaluator->setStates($state);
        try {
            foreach ($this->translation->checks as $name => $check) {
                if ($check->isInvariant() && $check !== $known) {
                    try {
                        $expr = $this->expressions[$name] ??= Parser::parseExpression($name);
                        if ($this->model->evaluator->evaluate($expr, $this->model->root) === BoolValue::of(false)) {
                            $violated[] = $check;
                        }
                    } catch (TlaEvaluationError|TlaAssertionError) {
                        // It says nothing about this state.
                    }
                }
            }
        } finally {
            $this->model->evaluator->setStates(null);
        }
        return $violated;
    }

    /**
     * Looks for a property that grows call after call with nothing to end it, before a
     * search that would not end either.
     */
    private function findGrowth(): ?string
    {
        if ($this->translation->isBounded) {
            return null;
        }
        $calls = [];
        foreach ($this->translation->actions as $action) {
            foreach ($this->enumerate($action) as $index => $arguments) {
                if ($index >= 50) {
                    break;
                }
                $calls[] = [$action, $arguments];
            }
        }
        $first = $this->findFirstState();
        $variables = array_keys($this->translation->properties);
        $budget = 10_000;
        foreach ($first === null ? [] : $variables as $variable) {
            $property = $this->translation->properties[$variable];
            $ways = $property->type->kind === Kind::Int
                ? [...($property->type->max === null ? [1] : []), ...($property->type->min === null ? [-1] : [])]
                : ($property->type->isArray() ? [1] : []);
            foreach ($property->type->values === null ? $ways : [] as $way) {
                $state = $first;
                for ($step = 0; $step < self::GROWTH; $step++) {
                    $next = null;
                    foreach ($calls as [$action, $arguments]) {
                        if (--$budget < 0) {
                            return null;
                        }
                        try {
                            $after = array_combine($variables, $this->perform($action, $arguments, $state)[1]);
                        } catch (TlaError) {
                            continue;
                        }
                        if ((self::measure($after[$variable]) - self::measure($state[$variable])) * $way > 0) {
                            $next = $after;
                            break;
                        }
                    }
                    // The checker stops where something is violated, however much it could grow.
                    if ($next === null || $this->findViolated($next, null) !== []) {
                        continue 2;
                    }
                    $state = $next;
                }
                $what = $property->type->isArray() ? "\${$property->name} has " . self::measure($state[$variable]) . ' elements' : "\${$property->name} is " . self::measure($state[$variable]);
                return "{$this->translation->class->file}:{$property->line}: after " . self::GROWTH . " calls {$what}, and there is no #[Constraint], so the states may never end. If this does not finish, bound it with one";
            }
        }
        return null;
    }

    /** @return array<string, Value>|null */
    private function findFirstState(): ?array
    {
        $constructor = $this->translation->constructor;
        if ($this->translation->firstState !== null) {
            $first = $this->model->evaluate($this->translation->firstState);
            return $first instanceof TupleValue ? array_combine(array_keys($this->translation->properties), $first->elements) : null;
        }
        foreach ($constructor === null ? [] : $this->enumerate($constructor) as $arguments) {
            try {
                [$call, $after] = $this->perform($constructor, $arguments, null);
            } catch (TlaError) {
                continue;
            }
            if ($call->thrown === null) {
                return array_combine(array_keys($this->translation->properties), $after);
            }
        }
        return null;
    }

    private static function measure(Value $value): int
    {
        return match (true) {
            $value instanceof IntValue => $value->value,
            $value instanceof TupleValue => count($value->elements),
            $value instanceof FunctionValue => count($value->domain),
            $value instanceof RecordValue => count($value->fields),
            default => 0,
        };
    }

    /**
     * The message of an error of evaluation, and the PHP line when it has one.
     *
     * @return array{string, array{string, int}|null}
     */
    private function explain(string $error): array
    {
        if (preg_match('/the second argument was:\n(".*")/', $error, $match) === 1) {
            $text = stripslashes(substr($match[1], 1, -1));
            if (preg_match('/^(.+?):(\d+): (.*)$/s', $text, $match) === 1) {
                $file = $this->translation->class->file;
                return [(preg_match('/^\w+::\w+\(\) throws /', $match[3]) === 1 ? '' : 'Cannot go on: ') . $match[3], [basename($file) === $match[1] ? $file : $match[1], (int) $match[2]]];
            }
            return [$text, null];
        }
        if (str_contains($error, 'Overflow')) {
            return ['Cannot go on: an integer left the 32-bit range the checker has. PHP has 64 bits, so this is a limit of the checker, not an error of the class; bound the state with #[Constraint] or smaller domains', null];
        }
        return ["Cannot go on: {$error}", null];
    }

    // The trace

    /** @return list<array{?Call, array<string, Value>}> */
    private function readSteps(): array
    {
        $steps = [];
        $before = null;
        foreach ($this->output->states as [$label, $texts]) {
            $state = array_map($this->model->evaluate(...), $texts);
            $steps[] = [$before === null ? $this->findConstructorCall($state) : $this->readCall($label, $before), $state];
            $before = $state;
        }
        return $steps;
    }

    /**
     * Reads a call from the label of an action, `<withdraw(3) line 9, col 5 of module Account>`.
     *
     * @param array<string, Value> $before
     */
    private function readCall(string $label, array $before): ?Call
    {
        if (preg_match('/^<(\w+)(?:\((.*)\))? line \d+, col \d+/s', $label, $match) !== 1 || !isset($this->translation->actions[$match[1]])) {
            return null;
        }
        $arguments = [];
        if (($match[2] ?? '') !== '') {
            $tuple = $this->model->evaluate("<<{$match[2]}>>");
            $arguments = $tuple instanceof TupleValue ? $tuple->elements : [];
        }
        $action = $this->translation->actions[$match[1]];
        try {
            return $this->perform($action, $arguments, $before)[0];
        } catch (TlaError) {
            return new Call($action->method, $arguments);
        }
    }

    /**
     * Works out what a call does.
     *
     * @param list<Value> $arguments
     * @param array<string, Value>|null $state null for the constructor
     * @return array{Call, list<Value>} the call and the properties after it
     */
    private function perform(Action $action, array $arguments, ?array $state): array
    {
        $this->model->evaluator->setStates($state);
        try {
            // Parsed once: many calls may be tried, and the evaluator compiles each expression it is given.
            $expr = $this->expressions[$action->outcome] ??= Parser::parseExpression($action->outcome);
            $outcome = $this->model->evaluator->evaluate($expr, $this->model->root, array_combine($action->parameters, $arguments));
        } finally {
            $this->model->evaluator->setStates(null);
        }
        if (!$outcome instanceof TupleValue || !$outcome->elements[4] instanceof TupleValue) {
            throw new \LogicException('An outcome is a tuple');
        }
        [$kind, $value, $line, $file, $after] = $outcome->elements;
        $isThrown = $kind instanceof StringValue && $kind->value === 'throw';
        $call = $isThrown && $value instanceof StringValue && $line instanceof IntValue && $file instanceof StringValue
            ? new Call($action->method, $arguments, null, ['class' => $value->value, 'file' => $file->value, 'line' => $line->value])
            : new Call($action->method, $arguments, $value, null, $line instanceof IntValue ? $line->value : null);
        return [$call, $after->elements];
    }

    /** @param array<string, Value> $state */
    private function findConstructorCall(array $state): ?Call
    {
        $constructor = $this->translation->constructor;
        if ($constructor === null) {
            return null;
        }
        $wanted = (new TupleValue(array_values($state)))->getKey();
        foreach ($this->enumerate($constructor) as $arguments) {
            try {
                [$call, $after] = $this->perform($constructor, $arguments, null);
            } catch (TlaEvaluationError|TlaAssertionError) {
                continue;
            }
            if ($call->thrown === null && (new TupleValue($after))->getKey() === $wanted) {
                return $call;
            }
        }
        return new Call($constructor->method, []);
    }

    /**
     * The call after the last step whose evaluation fails, or whose result an invariant cannot judge.
     *
     * @param list<array{?Call, array<string, Value>}> $steps
     */
    private function findFailedCall(array $steps): ?Call
    {
        $state = $steps === [] ? null : end($steps)[1];
        $actions = $state === null ? array_filter([$this->translation->constructor]) : $this->translation->actions;
        $variables = array_keys($this->translation->properties);
        foreach ($actions as $action) {
            foreach ($this->enumerate($action) as $arguments) {
                try {
                    [$call, $after] = $this->perform($action, $arguments, $state);
                } catch (TlaEvaluationError|TlaAssertionError $error) {
                    if ($this->isReported($error)) {
                        return new Call($action->method, $arguments);
                    }
                    continue;
                }
                if ($call->thrown !== null && $this->isBug($call)) {
                    return $call;
                }
                if ($state === null && $call->thrown !== null) {
                    continue;
                }
                $this->model->evaluator->setStates(array_combine($variables, $after));
                try {
                    foreach ($this->translation->checks as $name => $check) {
                        if ($check->isInvariant()) {
                            $expr = $this->expressions[$name] ??= Parser::parseExpression($name);
                            $this->model->evaluator->evaluate($expr, $this->model->root);
                        }
                    }
                } catch (TlaEvaluationError|TlaAssertionError $error) {
                    if ($this->isReported($error)) {
                        return $call;
                    }
                } finally {
                    $this->model->evaluator->setStates(null);
                }
            }
        }
        return null;
    }

    /** Whether the checker stopped because of this exception. */
    private function isBug(Call $call): bool
    {
        return $call->thrown !== null
            && str_contains(implode("\n", $this->output->errors), stripslashes(basename($call->thrown['file'])) . ":{$call->thrown['line']}: {$call->method->getLabel()} throws " . substr(Tla::string($call->thrown['class']), 1, -1));
    }

    /**
     * The methods of which nothing says what they do.
     *
     * @return array{list<string>, list<string>, bool} those that threw in every call of every state, what to say of those that
     *   could change the object and never did, and whether that is all that could
     */
    private function findIdle(): array
    {
        $waiting = $this->translation->actions;
        $find = fn (string $name) => $this->translation->class->getMethod($name)?->node;
        $writers = array_filter(array_map(static fn (Action $action) => Writes::find($action->method->node, $find), $this->translation->actions), is_int(...));
        $idle = $writers;
        $variables = array_keys($this->translation->properties);
        $states = array_filter([$this->findFirstState()]);
        if ($this->translation->constructor !== null) {
            $states = [];
            foreach ($this->enumerate($this->translation->constructor) as $arguments) {
                [$call, $after] = $this->perform($this->translation->constructor, $arguments, null);
                if ($call->thrown === null) {
                    $states[(new TupleValue($after))->getKey()] = array_combine($variables, $after);
                }
            }
            $states = array_values($states);
        }
        $seen = [];
        $budget = self::FINISHING;
        // Nearly always over in the first states.
        for ($at = 0; ($waiting !== [] || $idle !== []) && isset($states[$at]); $at++) {
            if (!$this->isInside($states[$at])) {
                continue;
            }
            foreach ($this->translation->actions as $name => $action) {
                foreach ($this->enumerate($action) as $arguments) {
                    if (--$budget < 0 || ($waiting === [] && $budget < self::FINISHING - self::CHANGING)) {
                        // Too few were seen to say that they never do.
                        $idle = [];
                        break 3;
                    }
                    [$call, $after] = $this->perform($action, $arguments, $states[$at]);
                    if ($call->thrown === null) {
                        unset($waiting[$name]);
                    }
                    $key = (new TupleValue($after))->getKey();
                    if ($key !== (new TupleValue(array_values($states[$at])))->getKey()) {
                        unset($idle[$name]);
                    }
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $states[] = array_combine($variables, $after);
                    }
                }
            }
        }
        $limit = $budget < 0 ? ' (in the first ' . self::FINISHING . ' calls)' : '';
        $told = [];
        foreach (array_diff_key($idle, $waiting) as $name => $line) {
            $method = $this->translation->actions[$name]->method;
            $told[] = Report::describeIdle($method->getLabel(), $method->class->file, $line);
        }
        return [
            [...$this->translation->neverFinished, ...array_values(array_map(static fn (Action $action) => $action->method->getLabel() . $limit, $waiting))],
            $told,
            $told !== [] && count($told) === count($writers),
        ];
    }

    /**
     * The translation has what methods change, and not what those return that change nothing: their code is run for that.
     *
     * @return list<string> notes
     */
    private function findBrokenPromises(): array
    {
        $class = $this->translation->class;
        if (array_filter($class->methods, static fn (MethodInfo $method) => $method->node->isPublic() && Promise::read($method->node) !== null) === []) {
            return [];
        }
        try {
            return ObjectChecker::check($class->file, $class->name, false, self::COMPARING, null, null, static fn (ObjectChecker $checker) => $checker->findBrokenPromises());
        } catch (TlaError $error) {
            return ["What the methods return was not compared with their PHPDoc: {$error->getMessage()}"];
        }
    }

    /** @param array<string, Value> $state */
    private function isInside(array $state): bool
    {
        $this->model->evaluator->setStates($state);
        try {
            foreach ($this->translation->constraints as $name) {
                if ($this->model->evaluator->evaluate($this->expressions[$name] ??= Parser::parseExpression($name), $this->model->root) !== BoolValue::of(true)) {
                    return false;
                }
            }
            return true;
        } finally {
            $this->model->evaluator->setStates(null);
        }
    }

    /** Whether the checker stopped for the same reason: positions in the module aside. */
    private function isReported(TlaError $error): bool
    {
        $reason = (string) preg_replace('/^\S+:\d+:\d+: /', '', $error->getMessage());
        return str_contains(implode("\n", $this->output->errors), $reason);
    }

    /** @return \Generator<list<Value>> every combination of arguments an action takes */
    private function enumerate(Action $action): \Generator
    {
        $sets = [];
        $count = 1;
        foreach ($action->domains as $domain) {
            $set = $this->model->evaluate($domain);
            $sets[] = $set instanceof SetValue ? $set->getElements() : [];
            $count *= count(end($sets));
        }
        if ($count <= self::MAX_CALLS) {
            yield from Values::product($sets);
        }
    }
}
