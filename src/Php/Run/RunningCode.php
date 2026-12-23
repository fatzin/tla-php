<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What reflection says of a generator or a fiber: where it is, and by which calls it got there. */
final class RunningCode
{
    private const string NO_FIBER = 'Cannot fetch information from a fiber that has not been started or is terminated';

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    public function describeGenerator(string $what, GeneratorObj $generator, int $options): mixed
    {
        $run = $generator->run;
        $scope = $run->scope;
        if ($what === 'is_closed') {
            return $run->isDone;
        }
        if ($what === 'function') {
            return match (true) {
                $scope->lambda !== null => ['closure', $scope->lambda],
                $scope->class !== null => ['method', $scope->class->name, $scope->function->name],
                default => ['function', $scope->function->name],
            };
        }
        if ($run->isDone) {
            throw $this->interpreter->error('ReflectionException', 'Cannot fetch information from a ' . (PHP_VERSION_ID < 80400 ? 'terminated' : 'closed') . ' Generator');
        }
        if ($what === 'line') {
            return $scope->line;
        }
        if ($what === 'file') {
            return Interpreter::showFile($scope->function->file);
        }
        if ($what === 'this') {
            return $scope->object;
        }
        $chain = [$generator];
        for ($one = $generator; $one->run->inner !== null; $one = $one->run->inner) {
            array_unshift($chain, $one->run->inner);
        }
        if ($what === 'executing') {
            return $chain[0];
        }
        $trace = [];
        foreach ($chain as $index => $one) {
            $outer = $chain[$index + 1]->run->scope ?? null;
            $trace[] = ($outer === null ? [] : ['file' => Interpreter::showFile($outer->function->file), 'line' => $outer->line]) + $this->interpreter->describeCall($one->run->scope, ($options & DEBUG_BACKTRACE_IGNORE_ARGS) === 0, ($options & DEBUG_BACKTRACE_PROVIDE_OBJECT) !== 0);
        }
        return $trace;
    }

    public function describeFiber(string $what, FiberObj $fiber, int $options): mixed
    {
        if ($what === 'callable') {
            if ($fiber->isDone) {
                throw $this->interpreter->error('Error', 'Cannot fetch the callable from a fiber that has terminated');
            }
            return $fiber->given instanceof \WeakReference ? $fiber->given->get() : $fiber->given;
        }
        if ($fiber->fiber === null || $fiber->isDone) {
            throw $this->interpreter->error('Error', self::NO_FIBER);
        }
        $isActive = $this->interpreter->fibers->active === $fiber;
        if ($what === 'trace') {
            $read = fn () => $this->interpreter->trace(withArguments: ($options & DEBUG_BACKTRACE_IGNORE_ARGS) === 0, withObjects: ($options & DEBUG_BACKTRACE_PROVIDE_OBJECT) !== 0, only: $fiber->isRunning ? $fiber : null);
            return $fiber->isRunning ? $read() : $this->visit($fiber, $read);
        }
        for ($inner = $isActive ? null : $this->interpreter->fibers->active; $inner !== null && $inner->previous !== $fiber; $inner = $inner->previous) {
        }
        for ($scope = $isActive ? $this->interpreter->current : ($fiber->isRunning ? $inner?->base?->caller : $fiber->stack['current'] ?? null); $scope !== null && $scope->isStub && $scope !== $fiber->base; $scope = $scope->caller) {
        }
        return match (true) {
            $scope === null || $scope === $fiber->base => null,
            $what === 'line' => $scope->line,
            default => Interpreter::showFile($scope->function->file),
        };
    }

    /** Reads something as if a fiber that waits was running. */
    private function visit(FiberObj $fiber, \Closure $read): mixed
    {
        $saved = $this->interpreter->leaveStack();
        [$active, $this->interpreter->fibers->active] = [$this->interpreter->fibers->active, null];
        $this->interpreter->enterStack($fiber->stack);
        try {
            return $read();
        } finally {
            $this->interpreter->fibers->active = $active;
            $this->interpreter->enterStack($saved);
        }
    }
}
