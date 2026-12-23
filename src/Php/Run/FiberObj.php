<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** A Fiber of the interpreted program, which runs in a fiber of the host. */
final class FiberObj extends MortalObj
{
    /** The fiber of the host, from start() on. */
    public ?\Fiber $fiber = null;
    /** What it calls. */
    public ?Lambda $callable = null;
    /** What was given for it. An object is not kept by this once it runs. */
    public mixed $given = null;
    public bool $isConstructed = false;
    public bool $isRunning = false;
    public bool $isDone = false;
    /** Whether an exception ended it. */
    public bool $hasFailed = false;
    /** Whether that was an error after which PHP does not go on. */
    public bool $hasEnded = false;
    /** Whether the program dropped it, and only its `finally` blocks have to run. */
    public bool $isClosing = false;
    /** What suspend() gives to who goes on with it, and then what that one gives back. */
    public mixed $value = null;
    public mixed $result = null;
    /** What the suspend() where it stopped has to throw. */
    public ?\Throwable $toThrow = null;
    /** The one that goes on when this one stops. */
    public ?FiberObj $previous = null;
    /** @var array<string, mixed> the calls that are running in it, while it is suspended */
    public array $stack = [];
    /** Stands below all of them, and for who goes on with it. */
    public ?Scope $base = null;
    /** @var list<array{0: ?Scope, 1: string, 2: array<int|string, mixed>, 3?: string}> the functions of PHP that were running when it was entered */
    public array $outer = [];

    /** @var array{array<string, mixed>, ?FiberObj}|null what ran when the host ended it */
    public ?array $replaced = null;

    public function __construct(Interpreter $interpreter)
    {
        parent::__construct('Fiber', [], $interpreter);
    }
}
