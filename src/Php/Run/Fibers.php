<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Stmt\Nop;

/**
 * Runs the fibers of a program in fibers of the host. The interpreter has one stack of calls, which is put away
 * when a fiber stops and put back when somebody goes on with it.
 */
final class Fibers
{
    /** The one that runs now. */
    public ?FiberObj $active = null;
    /** Whether the one that runs stops now, so that the generators it is in have to stop too. */
    public bool $isSuspending = false;
    /** @var list<Thrown> what fibers threw that the host ended */
    public array $lost = [];

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    /**
     * Whether the PHP that runs this can switch between fibers. PHP compiled to WebAssembly has the class, but the first
     * one that starts ends PHP itself, which nobody can catch: who runs it there says so with TLA_PHP_NO_FIBERS=1.
     */
    public static function areAvailable(): bool
    {
        return getenv('TLA_PHP_NO_FIBERS') !== '1';
    }

    /** @return \Fiber<mixed, mixed, mixed, mixed> */
    public function create(\Closure $do, string $what): \Fiber
    {
        return self::areAvailable() ? new \Fiber($do) : throw $this->interpreter->unsupported("{$what} needs fibers, which this PHP does not have");
    }

    public function error(string $message): Thrown
    {
        // Its constructor is not for others.
        $object = $this->interpreter->allocate($this->interpreter->need('FiberError'));
        [$object->props['file'], $object->props['line']] = $this->interpreter->where();
        [$object->props['message'], $object->props['trace']] = [$message, $this->interpreter->trace()];
        return new Thrown($object);
    }

    /** @param list<mixed> $args */
    public function call(string $what, FiberObj $fiber, array $args): mixed
    {
        switch ($what) {
            case 'construct':
                if ($fiber->isConstructed) {
                    throw $this->error('Cannot call constructor twice');
                }
                $fiber->isConstructed = true;
                $fiber->given = $args[0];
                $fiber->callable = $this->interpreter->toLambda($args[0], $why) ?? throw $this->interpreter->error('TypeError', "Fiber::__construct(): Argument #1 (\$callback) must be a valid callback, {$why}");
                return null;
            case 'start':
                if ($fiber->fiber !== null) {
                    throw $this->error('Cannot start a fiber that has already been started');
                }
                $callable = $fiber->callable ?? throw $this->interpreter->error('Error', 'Fiber has not been constructed');
                // Two pages of memory: one to run in, and one that guards its end.
                if ($this->interpreter->isCommandLine && ($this->interpreter->settings()->getQuantity('fiber.stack_size') ?? 8192) < 8192) {
                    throw $this->interpreter->error('Exception', 'Fiber stack size is too small, it needs to be at least 8192 bytes');
                }
                $fiber->callable = null;
                $fiber->given = $fiber->given instanceof Obj ? \WeakReference::create($fiber->given) : $fiber->given;
                $weak = \WeakReference::create($fiber);
                $fiber->fiber = $this->create(function () use ($weak, &$callable, &$args): void {
                    [$lambda, $given, $callable, $args] = [$callable, $args, null, null];
                    try {
                        $result = $this->interpreter->callLambda($lambda, $given, true);
                        $weak->get()->result = $result;
                    } catch (\Throwable $error) {
                        if (!$this->release($weak, $error)) {
                            throw $error;
                        }
                        return;
                    }
                    $this->release($weak);
                }, 'A Fiber');
                return $this->enter($fiber, null, null);
            case 'resume':
            case 'throw':
                if ($fiber->fiber === null || $fiber->isRunning || $fiber->isDone) {
                    throw $this->error('Cannot resume a fiber that is not suspended');
                }
                return $what === 'resume' ? $this->enter($fiber, $args[0] ?? null, null) : $this->enter($fiber, null, new Thrown($args[0]));
            case 'isstarted':
                return $fiber->fiber !== null;
            case 'issuspended':
                return $fiber->fiber !== null && !$fiber->isRunning && !$fiber->isDone;
            case 'isrunning':
                return $fiber->isRunning;
            case 'isterminated':
                return $fiber->isDone;
        }
        if (!$fiber->isDone || $fiber->hasFailed) {
            throw $this->error('Cannot get fiber return value: ' . match (true) {
                $fiber->fiber === null => 'The fiber has not been started',
                $fiber->hasEnded => 'The fiber exited with a fatal error',
                $fiber->hasFailed => 'The fiber threw an exception',
                default => 'The fiber has not returned',
            });
        }
        return $fiber->result;
    }

    /** Runs work of PHP itself in a fiber, which the program can only suspend and go on with. */
    public function run(string $name, \Closure $do): void
    {
        $fiber = new FiberObj($this->interpreter);
        $fiber->fiber = $this->create(function () use ($name, $do): void {
            $interpreter = $this->interpreter;
            $interpreter->current = new Scope(new FunctionDef($name, new Nop(), [], null, [], '', false, false), $interpreter->current, isStub: true);
            $do();
        }, "{$name}()");
        $this->enter($fiber, null, null);
        // One that ended is not to be closed: to look for more work would find it for ever.
        $fiber->isDestroyed = $fiber->isDone;
    }

    /** Runs a fiber until it stops or ends, and says what it stopped with. */
    private function enter(FiberObj $fiber, mixed $value, ?\Throwable $toThrow): mixed
    {
        $interpreter = $this->interpreter;
        $host = $fiber->fiber ?? throw new \LogicException('The fiber was not started');
        $saved = $interpreter->leaveStack();
        if ($fiber->base === null) {
            $fiber->base = new Scope(new FunctionDef('', new Nop(), [], null, [], '', false, false), null, isStub: true);
            // An @ around start() does not count inside.
            $reporting = $interpreter->isCommandLine ? $interpreter->settings()->get('error_reporting') : $interpreter->reporting;
            $reporting = $reporting === '' ? E_ALL : (int) $reporting;
            $fiber->stack = ['current' => $fiber->base, 'reporting' => $reporting];
        }
        $fiber->base->caller = $saved['current'];
        $interpreter->enterStack($fiber->stack);
        [$fiber->stack, $fiber->outer, $fiber->value, $fiber->toThrow] = [[], $saved['running'], $value, $toThrow];
        [$fiber->previous, $this->active, $fiber->isRunning] = [$this->active, $fiber, true];
        unset($value, $toThrow);
        try {
            $host->isStarted() ? $host->resume() : $host->start();
            while ($interpreter->isPaused) {
                \Fiber::suspend();
                $host->resume();
            }
        } catch (\Throwable $error) {
            $fiber->hasFailed = true;
            $fiber->hasEnded = $error instanceof Exited && $error->isFatal;
            throw $error;
        } finally {
            [$this->isSuspending, $this->active] = [false, $fiber->previous];
            // What it was called by, and that has the fiber itself, must not be kept by it.
            [$fiber->previous, $fiber->isRunning, $fiber->outer, $fiber->base->caller] = [null, false, [], null];
            $fiber->isDone = $host->isTerminated();
            $interpreter->enterStack($saved);
        }
        [$given, $fiber->value] = [$fiber->value, null];
        return $fiber->isDone ? null : $given;
    }

    public function suspend(mixed $value): mixed
    {
        $fiber = $this->active ?? throw $this->error('Cannot suspend outside of a fiber');
        if ($fiber->isClosing) {
            throw $this->error('Cannot suspend in a force-closed fiber');
        }
        $fiber->value = $value;
        $fiber->stack = $this->interpreter->leaveStack();
        $this->isSuspending = true;
        // Nothing here may keep a fiber that nobody goes on with.
        $weak = \WeakReference::create($fiber);
        unset($value, $fiber);
        $this->pause($weak);
        $fiber = $weak->get() ?? throw new \LogicException('The fiber is gone');
        [$given, $fiber->value, $toThrow, $fiber->toThrow] = [$fiber->value, null, $fiber->toThrow, null];
        if ($toThrow instanceof Closing) {
            $this->closeGenerators();
        }
        return $toThrow === null ? $given : throw $toThrow;
    }

    /**
     * Stops the fiber of the host that runs. The host itself ends it when it finds it in a cycle that nothing refers to:
     * then its `finally` blocks run here, as when the program drops one.
     *
     * @param \WeakReference<FiberObj> $weak
     * @param ?\Fiber $inner that of a generator which the fiber was in when it stopped, and which has to end first
     */
    public function pause(\WeakReference $weak, ?\Fiber $inner = null): void
    {
        $isBack = false;
        try {
            \Fiber::suspend();
            $isBack = true;
        } finally {
            $fiber = $isBack || $this->interpreter->isOver() ? null : $weak->get();
            if ($fiber !== null) {
                $this->replace($fiber);
                if ($inner?->isSuspended() === true) {
                    $fiber->toThrow = new Closing();
                    unset($fiber);
                    $inner->resume();
                    // The generator gave back what ran before, and the rest of the fiber has to end too.
                    $fiber = $weak->get();
                    $fiber === null || $this->replace($fiber);
                    unset($fiber);
                }
                $this->closeGenerators();
                throw new Closing();
            }
        }
    }

    /** Puts a fiber that the host ends in the place of what runs. */
    private function replace(FiberObj $fiber): void
    {
        if ($fiber->replaced === null) {
            $fiber->replaced = [$this->interpreter->leaveStack(), $this->active];
            $this->interpreter->enterStack($fiber->stack);
            [$fiber->isClosing, $fiber->isRunning, $fiber->stack, $this->active] = [true, true, [], $fiber];
        }
    }

    /** The generators that a fiber was in when it was dropped cannot give anything any more. */
    private function closeGenerators(): void
    {
        for ($scope = $this->interpreter->current; $scope !== null; $scope = $scope->caller) {
            if ($scope->generator !== null) {
                $scope->generator->isClosing = true;
            }
        }
    }

    /** Stops a generator that is in the fiber which stops, with the one that it runs in the host. */
    public function pauseOuter(\Fiber $inner): void
    {
        $this->pause(\WeakReference::create($this->active ?? throw new \LogicException('No fiber runs')), $inner);
    }

    /** Whether the body of a generator ends because the host ended the fiber that it was in. */
    public function releaseInner(\Throwable $error): bool
    {
        return $error instanceof Closing && $this->active?->replaced !== null && $this->release(\WeakReference::create($this->active), $error, true);
    }

    /**
     * Puts back what ran when the host ended a fiber.
     *
     * @param \WeakReference<FiberObj> $weak
     * @return bool whether it did
     */
    public function release(\WeakReference $weak, ?\Throwable $error = null, bool $isGenerator = false): bool
    {
        $fiber = $weak->get();
        if ($fiber?->replaced === null) {
            return false;
        }
        [$saved, $this->active] = $fiber->replaced;
        if ($isGenerator) {
            $fiber->stack = $this->interpreter->leaveStack();
        }
        [$fiber->replaced, $fiber->isRunning, $fiber->isDone] = [null, false, !$isGenerator];
        $this->interpreter->enterStack($saved);
        if ($error instanceof Thrown) {
            $this->lost[] = $error;
        } elseif ($error !== null && !$error instanceof Closing) {
            throw $error;
        }
        return true;
    }

    /** Runs the `finally` blocks of a fiber that the program dropped, as PHP does. */
    public function close(FiberObj $fiber): void
    {
        if ($fiber->fiber === null || $fiber->isDone || $fiber->isRunning) {
            return;
        }
        $fiber->isClosing = true;
        try {
            $this->enter($fiber, null, new Closing());
        } catch (Closing) {
        }
    }
}
