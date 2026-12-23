<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Expr;

/** The methods of the class Closure. */
final readonly class Closures
{
    private const array PARAMETERS = [
        'bind' => [2, 3, ['closure', 'newThis', 'newScope']],
        'bindto' => [1, 2, ['newThis', 'newScope']],
        'call' => [1, null, ['newThis']],
        'fromcallable' => [1, 1, ['callback']],
        'getcurrent' => [0, 0, []],
    ];
    private const array NAMES = ['bind' => 'bind', 'bindto' => 'bindTo', 'call' => 'call', 'fromcallable' => 'fromCallable', 'getcurrent' => 'getCurrent', '__invoke' => '__invoke'];

    public function __construct(private Interpreter $interpreter) {}

    public static function hasMethod(string $name, bool $isStatic): bool
    {
        return in_array(strtolower($name), $isStatic ? ['bind', 'fromcallable', ...(PHP_VERSION_ID < 80500 ? [] : ['getcurrent'])] : ['bindto', 'call', '__invoke'], true);
    }

    /**
     * @param Lambda|null $closure the one whose method is called, or null for a static method
     * @param array<int|string, mixed> $args
     */
    public function call(?Lambda $closure, string $name, array $args): mixed
    {
        $key = strtolower($name);
        $isStatic = in_array($key, ['bind', 'fromcallable', 'getcurrent'], true);
        if (!self::hasMethod($name, $isStatic) || (!$isStatic && $closure === null)) {
            throw $this->interpreter->error('Error', isset(self::NAMES[$key]) && self::hasMethod($name, $isStatic) ? 'Non-static method Closure::' . self::NAMES[$key] . '() cannot be called statically' : "Call to undefined method Closure::{$name}()");
        }
        $current = $this->interpreter->current;
        $this->interpreter->running[] = [$current, self::NAMES[$key], $args, 'Closure', $isStatic ? '::' : '->'];
        try {
            if ($key === '__invoke') {
                return $this->interpreter->callLambda($closure, $args, false);
            }
            $args = $this->check($key, $args);
            return match ($key) {
                'bind' => $this->bind($args[0], $args[1], array_key_exists(2, $args) ? $args[2] : 'static'),
                'bindto' => $this->bind($closure, $args[0], array_key_exists(1, $args) ? $args[1] : 'static'),
                'fromcallable' => $this->wrap($args[0], $why) ?? throw $this->interpreter->error('TypeError', "Failed to create closure from callable: {$why}"),
                'getcurrent' => $current?->lambda !== null && $current->lambda->function->node instanceof Expr ? $current->lambda : throw $this->interpreter->error('Error', 'Current function is not a closure'),
                'call' => $this->callWith($closure, $args),
            };
        } finally {
            array_pop($this->interpreter->running);
        }
    }

    private function wrap(mixed $callable, ?string &$why): ?Lambda
    {
        $closure = $this->interpreter->toLambda($callable, $why)?->getOwn();
        if ($closure?->magic !== null && $closure !== $callable) {
            $closure->isBare = true;
        }
        return $closure;
    }

    /** @param array<int|string, mixed> $args */
    private function callWith(Lambda $closure, array $args): mixed
    {
        $object = $args[0];
        unset($args[0]);
        $given = [];
        foreach ($args as $key => $_) {
            if (is_int($key)) {
                $given[] = &$args[$key];
            } else {
                $given[$key] = &$args[$key];
            }
        }
        $bound = $this->bind($closure, $object, $object);
        return $bound === null ? null : $this->interpreter->callLambda($bound, $given, true);
    }

    /**
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed> the arguments by position
     */
    private function check(string $name, array $args): array
    {
        [$least, $most, $names] = self::PARAMETERS[$name];
        $shown = 'Closure::' . self::NAMES[$name] . '()';
        foreach ($names as $at => $parameter) {
            if (array_key_exists($parameter, $args)) {
                $args[$at] = $args[$parameter];
                unset($args[$parameter]);
            }
        }
        $count = count($args);
        if ($count < $least || ($most !== null && $count > $most)) {
            $wanted = $count < $least ? $least : $most;
            throw $this->interpreter->error('ArgumentCountError', "{$shown} expects " . ($least === $most ? 'exactly' : ($count < $least ? 'at least' : 'at most')) . " {$wanted} argument" . ($wanted === 1 ? '' : 's') . ", {$count} given");
        }
        foreach ($names as $at => $parameter) {
            $value = $args[$at] ?? null;
            [$fits, $type] = match ($parameter) {
                'closure' => [$value instanceof Lambda, 'Closure'],
                'newThis' => $name === 'call' ? [$value instanceof Obj, 'object'] : [$value === null || $value instanceof Obj, '?object'],
                'newScope' => [is_scalar($value) || $value === null || $value instanceof Obj, 'object|string|null'],
                default => [true, ''],
            };
            if (!$fits) {
                throw $this->interpreter->error('TypeError', "{$shown}: Argument #" . ($at + 1) . " (\${$parameter}) must be of type {$type}, " . Types::nameOf($value) . ' given');
            }
        }
        return $args;
    }

    /** A copy of a closure with another `$this` and another scope, or null where PHP warns. */
    public function bind(Lambda $closure, ?Obj $object, mixed $scope): ?Lambda
    {
        $interpreter = $this->interpreter;
        $class = $scope === 'static' ? $closure->scope : ($scope instanceof Obj ? $interpreter->classOf($scope) : ($scope === null ? null : $interpreter->findClass((string) $scope)));
        if ($class === null && $scope !== 'static' && $scope !== null) {
            $interpreter->warn('Class "' . (string) $scope . '" not found');
            return null;
        }
        $f = $closure->function;
        $isMade = $closure->isMade();
        $isStatic = $isMade ? $f->isStatic : ($f->node instanceof Expr\Closure || $f->node instanceof Expr\ArrowFunction) && $f->node->static;
        $isMethod = $isMade && ($f->class !== null || $closure->magic !== null || $closure->invokes !== null);
        $label = $closure->invokes !== null ? 'Closure::__invoke()' : (($closure->magic ?? $f->class)?->name . "::{$f->name}()");
        $problem = match (true) {
            $object !== null && $isStatic => 'Cannot bind an instance to a static closure',
            $object !== null && $isMethod && !$interpreter->classOf($object)->isA($closure->invokes !== null ? 'Closure' : ($closure->magic ?? $f->class)->name) => "Cannot bind method {$label} to object of class {$interpreter->showClass($object->class)}",
            $object === null && $isMethod && !$isStatic => 'Cannot unbind $this of method',
            $object === null && !$isMade && $closure->object !== null && $f->usesThis() => 'Cannot unbind $this of closure using $this',
            $class !== null && $class !== $closure->scope && $class->isStub && !str_starts_with($f->file, Program::getStubDirectory()) && Program::isOfPhp($class->name) => "Cannot bind closure to scope of internal class {$class->name}",
            $isMade && $class !== $closure->scope => 'Cannot rebind scope of closure created from ' . ($isMethod ? 'method' : 'function'),
            default => null,
        };
        if ($problem !== null) {
            $interpreter->warn($problem . $interpreter->failsLater());
            return null;
        }
        // A closure with an object and no class gets that of closures.
        $class ??= $object === null || $isMade || !$interpreter->isCommandLine ? null : $interpreter->need('Closure');
        return $interpreter->copyLambda($closure, $object, $class);
    }
}
