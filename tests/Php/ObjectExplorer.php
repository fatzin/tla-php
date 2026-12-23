<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use TlaPhp\Check\CheckResult;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Config\ConfigParser;
use TlaPhp\Error\TlaAssertionError;
use TlaPhp\Eval\Model;
use TlaPhp\Php\Action;
use TlaPhp\Php\Kind;
use TlaPhp\Php\Translation;
use TlaPhp\Php\Type;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Parser;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Explores the real PHP objects of a class breadth-first, calling their
 * methods with the arguments the translation uses, and compares what happens
 * with the specification: the reachable states the checker finds, and for
 * every state and call the result, the exception and the properties after it.
 */
final class ObjectExplorer
{
    private readonly Model $model;
    /** @var array<string, Expr> parsed expressions, by text */
    private array $expressions = [];
    /** @var array<string, true> the states the checker visits, as readable text */
    private array $modelStates = [];
    /** @var list<string> */
    public array $differences = [];
    /** @var array<string, true> */
    public array $states = [];
    public int $calls = 0;
    /** @var array<string, true> objects explored, serialized with their arrays in order */
    public array $visited = [];
    private ?int $maxStates = null;
    public int $throws = 0;
    /** Calls that PHP answers with a warning, where the checker must stop. */
    public int $stops = 0;
    /** Calls that the checker stops at and says why, though PHP goes on, such as null + 1. */
    public int $refusals = 0;
    public CheckResult $result;

    public function __construct(private readonly Translation $translation)
    {
        $module = str_replace("\n====", "\nPhpDump == PrintT(vars)\n\n====", $translation->module);
        // First, so that it also prints the state that violates another invariant; and nothing stops the search early.
        $config = (string) preg_replace('/^(INVARIANT|PROPERTY) .*\n/m', '', $translation->config) . "INVARIANT PhpDump\n";
        $this->model = new Model(
            Parser::parseModule($module, 'Test.tla'),
            ConfigParser::parse($config, 'Test.cfg'),
            [],
            function (string $text): void {
                $state = $this->model->evaluate($text);
                $this->modelStates[$this->show($this->decodeState($state instanceof TupleValue ? $state->elements : []))] = true;
            },
        );
    }

    /** @param array<string, Value> $locals */
    private function evaluate(string $text, array $locals = []): Value
    {
        $expr = $this->expressions[$text] ??= Parser::parseExpression($text);
        return $this->model->evaluator->evaluate($expr, $this->model->root, $locals);
    }

    /** @param int|null $maxStates how many states to explore; the checker's are only compared without a limit */
    public function compare(?int $maxStates = null): void
    {
        $this->maxStates = $maxStates;
        set_error_handler(static function (int $_level, string $message): never {
            throw new \ErrorException($message);
        });
        try {
            $this->explore();
        } finally {
            restore_error_handler();
        }
        if ($maxStates !== null) {
            return;
        }
        $this->result = (new ModelChecker($this->model, static function (string $_line): void {}, false))->run();
        if ($this->result->exitCode !== 0) {
            $this->differences[] = "The checker ends with {$this->result->exitCode}";
        }
        foreach (array_keys(array_diff_key($this->states, $this->modelStates)) as $state) {
            $this->differences[] = "Only PHP reaches {$state}";
        }
        foreach (array_keys(array_diff_key($this->modelStates, $this->states)) as $state) {
            $this->differences[] = "Only the model reaches {$state}";
        }
    }

    private function explore(): void
    {
        $name = $this->translation->class->name;
        $class = new \ReflectionClass($name);
        $queue = [];
        $visit = function (object $object) use (&$queue): void {
            // The model forgets the order of the keys of a map: every order PHP
            // can reach is explored, and all must behave as the model says.
            $ordered = serialize($object);
            if ($this->maxStates !== null && strlen($ordered) > 600) {
                return; // a sample does not follow arrays that grow for ever
            }
            if (isset($this->visited[$ordered]) || count($this->visited) >= ($this->maxStates ?? PHP_INT_MAX)) {
                return;
            }
            $this->visited[$ordered] = true;
            $this->states[$this->show($this->readObject($object))] = true;
            $this->compareChecks($object);
            foreach ($this->translation->class->methods as $method) {
                if ($method->has('Constraint') && !(new \ReflectionMethod($object, $method->name))->invoke($object)) {
                    return;
                }
            }
            $queue[] = $object;
        };
        if ($this->translation->constructor === null) {
            $visit($class->newInstance());
        } else {
            foreach ($this->enumerate($this->translation->constructor) as $arguments) {
                $native = $this->decodeArguments($this->translation->constructor, $arguments);
                try {
                    $object = $class->newInstanceArgs($native);
                } catch (\Throwable $error) {
                    $this->compareOutcome($this->translation->constructor, $arguments, null, $error, null, null);
                    continue;
                }
                $this->compareOutcome($this->translation->constructor, $arguments, null, null, null, $object);
                $visit($object);
            }
        }
        while ($queue !== []) {
            $object = array_shift($queue);
            foreach ($this->translation->actions as $action) {
                foreach ($this->enumerate($action) as $arguments) {
                    if ($this->maxStates !== null && $this->isRefused($action, $arguments, $object)) {
                        $this->refusals++;
                        continue;
                    }
                    $copy = clone $object;
                    $thrown = null;
                    $returned = null;
                    try {
                        $returned = $copy->{$action->method->name}(...$this->decodeArguments($action, $arguments));
                    } catch (\Throwable $error) {
                        $thrown = $error;
                    }
                    $this->calls++;
                    if ($this->compareOutcome($action, $arguments, $object, $thrown, $returned, $copy)) {
                        $visit($copy);
                    }
                }
            }
        }
    }

    /**
     * Whether the model stops at a call that PHP may not even end, such as an endless loop.
     *
     * @param list<Value> $arguments
     */
    private function isRefused(Action $action, array $arguments, object $before): bool
    {
        $this->model->evaluator->setStates($this->encodeObject($before));
        try {
            $this->evaluate($action->outcome, array_combine($action->parameters, $arguments));
            return false;
        } catch (TlaAssertionError $error) {
            return self::isRefusal($error);
        }
    }

    private static function isRefusal(TlaAssertionError $error): bool
    {
        return preg_match('/null is (used as|stored in)|leaves a gap|did not end|the divisor is 0/', $error->getMessage()) === 1;
    }

    /** Invariants and other predicates have the same value in PHP and in the model. */
    private function compareChecks(object $object): void
    {
        $this->model->evaluator->setStates($this->encodeObject($object));
        foreach ($this->translation->class->methods as $method) {
            if ($method->has('Invariant') || $method->has('Constraint') || $method->has('Eventually')) {
                $real = (new \ReflectionMethod($object, $method->name))->invoke($object);
                $value = $this->evaluate($method->name);
                if (!$value instanceof BoolValue || $value->value !== $real) {
                    $this->differences[] = "{$method->name}() is " . json_encode($real) . ' in ' . $this->show($this->readObject($object)) . ' but ' . Values::format($value) . ' in the model';
                }
            }
        }
    }

    /**
     * @param list<Value> $arguments
     * @return bool whether the model goes on after this call
     */
    private function compareOutcome(Action $action, array $arguments, ?object $before, ?\Throwable $thrown, mixed $returned, ?object $after): bool
    {
        $label = $action->method->name . '(' . implode(', ', array_map(Values::format(...), $arguments)) . ')'
            . ($before === null ? '' : ' in ' . $this->show($this->readObject($before)));
        $this->model->evaluator->setStates($before === null ? null : $this->encodeObject($before));
        try {
            $outcome = $this->evaluate($action->outcome, array_combine($action->parameters, $arguments));
        } catch (TlaAssertionError $error) {
            if (self::isRefusal($error)) {
                $this->refusals++;
                return false;
            }
            $this->stops++;
            if (!$thrown instanceof \ErrorException) {
                $this->differences[] = "{$label}: the model stops ({$error->getMessage()}), PHP does not";
            }
            return false;
        }
        if ($thrown instanceof \ErrorException) {
            $this->differences[] = "{$label}: PHP warns ({$thrown->getMessage()}), the model does not stop";
            return false;
        }
        if (!$outcome instanceof TupleValue) {
            throw new \LogicException();
        }
        [$kind, $value, , , $state] = $outcome->elements;
        $isThrown = $kind instanceof StringValue && $kind->value === 'throw';
        if ($isThrown !== ($thrown !== null)) {
            $this->differences[] = "{$label}: " . ($thrown === null ? 'PHP returns, the model throws' : 'PHP throws ' . $thrown::class . ' (' . $thrown->getMessage() . '), the model returns');
            return false;
        }
        if ($thrown !== null) {
            $this->throws++;
            if ($value instanceof StringValue && $value->value !== $thrown::class) {
                $this->differences[] = "{$label}: PHP throws " . $thrown::class . ", the model {$value->value}";
            }
        } elseif ($before !== null) {
            $type = $action->method->getReturnType();
            $real = $this->show($returned === $after ? '$this' : self::normalize($returned, $type));
            $model = $this->show(self::decode($value, $type));
            if ($real !== $model) {
                $this->differences[] = "{$label}: PHP returns {$real}, the model {$model}";
            }
        }
        if ($after !== null && $state instanceof TupleValue) {
            $real = $this->show($this->readObject($after));
            $model = $this->show($this->decodeState($state->elements));
            if ($real !== $model) {
                $this->differences[] = "{$label}: PHP goes to {$real}, the model to {$model}";
            }
            if ($before !== null) {
                $this->compareAction($action, $arguments, $before, $after, $thrown !== null, $label);
            }
        }
        return true;
    }

    /**
     * The action the checker runs allows the step PHP makes. The outcome above
     * comes from the same translation, but it is another formula.
     *
     * @param list<Value> $arguments
     */
    private function compareAction(Action $action, array $arguments, object $before, object $after, bool $isThrown, string $label): void
    {
        $name = (string) array_search($action, $this->translation->actions, true);
        $call = $action->parameters === [] ? $name : "{$name}(" . implode(', ', $action->parameters) . ')';
        [$from, $to] = [$this->encodeObject($before), $this->encodeObject($after)];
        $isSame = $this->show($this->readObject($before)) === $this->show($this->readObject($after));
        $this->model->evaluator->setStates($from, $to);
        $value = $this->evaluate($call, array_combine($action->parameters, $arguments));
        // A call that changes nothing is a step, unless it throws or the method never changes anything.
        if (!$value instanceof BoolValue || $value->value !== !(($isThrown || !$action->changes) && $isSame)) {
            $this->differences[] = "{$label}: the action is " . Values::format($value) . ' for the step PHP makes';
        }
        if (!$isSame) {
            $this->model->evaluator->setStates($from, $from);
            $value = $this->evaluate($call, array_combine($action->parameters, $arguments));
            if (!$value instanceof BoolValue || $value->value) {
                $this->differences[] = "{$label}: the action allows a step that changes nothing";
            }
        }
    }

    // Values in both forms

    /** @return array<string, mixed> */
    private function readObject(object $object): array
    {
        $state = [];
        foreach ($this->translation->class->properties as $name => $property) {
            $state[$name] = self::normalize((new \ReflectionProperty($object, $name))->getValue($object), $property->type);
        }
        return $state;
    }

    /** PHP values with enums as names, and maps as sorted pairs: the model has no key order. */
    private static function normalize(mixed $value, ?Type $type): mixed
    {
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if (!is_array($value)) {
            return $value;
        }
        $items = array_map(static fn (mixed $item) => self::normalize($item, $type?->value), $value);
        if ($type?->kind === Kind::Map || !array_is_list($value)) {
            ksort($items);
            return ['map' => array_map(null, array_keys($items), array_values($items))];
        }
        return $items;
    }

    /**
     * @param list<Value> $values
     * @return array<string, mixed>
     */
    private function decodeState(array $values): array
    {
        $state = [];
        foreach (array_values($this->translation->class->properties) as $index => $property) {
            $state[$property->name] = self::decode($values[$index], $property->type);
        }
        return $state;
    }

    private static function decode(Value $value, ?Type $type): mixed
    {
        if ($value instanceof ModelValue) {
            return null;
        }
        if ($value instanceof IntValue || $value instanceof BoolValue || $value instanceof StringValue) {
            return $value->value;
        }
        if (!$value instanceof FunctionLike) {
            throw new \LogicException(Values::format($value));
        }
        [$keys, $items] = $value->getPairs();
        $items = array_map(static fn (Value $item) => self::decode($item, $type?->value), $items);
        if ($type?->kind === Kind::Map) {
            $map = [];
            foreach ($keys as $index => $key) {
                $map[$key instanceof IntValue || $key instanceof StringValue ? $key->value : ''] = $items[$index];
            }
            ksort($map);
            return ['map' => array_map(null, array_keys($map), array_values($map))];
        }
        return $items;
    }

    private function show(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, Value> */
    private function encodeObject(object $object): array
    {
        $state = [];
        foreach ($this->translation->properties as $variable => $property) {
            $state[$variable] = self::encode((new \ReflectionProperty($object, $property->name))->getValue($object), $property->type);
        }
        return $state;
    }

    private static function encode(mixed $value, Type $type): Value
    {
        if (is_array($value)) {
            $items = array_map(static fn (mixed $item) => self::encode($item, $type->value ?? $type), $value);
            return $type->kind === Kind::Map
                ? Values::makeFunction(array_map(static fn (int|string $key) => is_int($key) ? IntValue::of($key) : new StringValue($key), array_keys($items)), array_values($items))
                : new TupleValue(array_values($items));
        }
        return match (true) {
            $value === null => new ModelValue('null'),
            is_int($value) => IntValue::of($value),
            is_bool($value) => BoolValue::of($value),
            $value instanceof \UnitEnum => new StringValue($value->name),
            default => new StringValue((string) $value),
        };
    }

    /**
     * @param list<Value> $arguments
     * @return list<mixed>
     */
    private function decodeArguments(Action $action, array $arguments): array
    {
        $native = [];
        foreach ($action->method->getParameters() as $index => $parameter) {
            $native[] = self::toNative($arguments[$index], $parameter->type);
        }
        return $native;
    }

    private static function toNative(Value $value, Type $type): mixed
    {
        if ($type->kind === Kind::Enum && $value instanceof StringValue) {
            return constant("{$type->enum?->name}::{$value->value}");
        }
        if ($value instanceof FunctionLike) {
            [$keys, $items] = $value->getPairs();
            $native = [];
            foreach ($items as $index => $item) {
                $key = $keys[$index];
                $native[$type->kind === Kind::Map && ($key instanceof IntValue || $key instanceof StringValue) ? $key->value : $index] = self::toNative($item, $type->value ?? $type);
            }
            return $native;
        }
        return self::decode($value, $type);
    }

    /** @return iterable<list<Value>> */
    private function enumerate(Action $action): iterable
    {
        $this->model->evaluator->setStates(null);
        $sets = [];
        foreach ($action->domains as $domain) {
            $set = $this->model->evaluate($domain);
            $sets[] = $set instanceof SetValue ? $set->getElements() : [];
        }
        return iterator_to_array(Values::product($sets), false);
    }
}
