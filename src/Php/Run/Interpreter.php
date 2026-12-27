<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use TlaPhp\Php\PhpSourceError;

/**
 * Runs PHP as written, without executing it: the program's code only ever reads
 * and writes this object's memory, and reaches the world through the Bridge.
 *
 * Values are the host's own scalars and arrays, and references are the host's
 * references, so copying, aliasing, arithmetic and comparison are PHP's. What it
 * cannot run exactly is an error with its file and line (PhpSourceError), and
 * where PHP would only warn it stops (Halt).
 */
final class Interpreter
{
    private const int NORMAL = 0;
    private const int RETURN = 1;
    private const int BREAK = 2;
    private const int GOTO = 4;
    private const int CONTINUE = 3;
    private const int MAX_DEPTH = 400;

    public ?Scope $current = null;
    /** Whether it runs a whole program, as the command line of PHP does: then objects have numbers, exceptions know the calls that led to them, and deprecations are printed. */
    public bool $isCommandLine = false;
    public bool $collectsCycles = true;
    /** The scope of the code outside of functions. */
    public ?Scope $globals = null;
    /** What date_default_timezone_set() said last. */
    public string $timezone = 'UTC';

    /** @var array<string, mixed> constants made by define() */
    public array $defined = [];
    /** @var list<array{0: ?Scope, 1: string, 2: array<int|string, mixed>, 3?: string}> the functions of PHP that are running, with the scope that called each and the class it is a method of */
    public array $running = [];
    /** What runs the classes that the host has, for a program on the command line. */
    public ?HostObjects $hosts = null;
    /** @var list<array{mixed, int}|null> what set_error_handler() was given, the last one in use */
    public array $errorHandlers = [];
    /** What the program wants to hear about. */
    public int $reporting = E_ALL;
    /** @var list<mixed> */
    public array $exceptionHandlers = [];
    public ?Autoload $autoload = null;
    /** @var list<array{mixed, array<mixed>}> */
    public array $shutdowns = [];
    /** @var list<Ticker> what register_tick_function() took */
    public array $tickers = [];
    private int $ticks = 0;
    /** @var list<array{string, mixed}> what was printed before each ob_start() that is open, and its callback */
    public array $buffers = [];
    /** What was printed. */
    public string $output = '';
    /** @var array<string, true> files included, for include_once */
    private array $included = [];
    /** @var array<string, true> functions that a file declares in a condition, whose declaration was reached */
    private array $reached = [];
    /** @var array<string, true> what a report should mention */
    public array $notes = [];
    /** Whether a destructor runs as soon as nothing refers to its object. Otherwise only stubs have one, which runs when the statement that made the object ends. */
    public bool $destroysAtOnce = true;
    /** Whether the program asked to look for objects that only refer to each other, and they are destroyed now. */
    public bool $collects = false;
    /** Counts the processes that ran: objects of another one are not destroyed in this one. */
    public int $age = 0;
    /** Whether the program ended, with all that PHP still runs then. */
    private bool $isOver = false;

    public function isOver(): bool
    {
        return $this->isOver;
    }
    /** @var \WeakMap<MortalObj|GeneratorRun, true> what has to run something before it is gone */
    private \WeakMap $mortals;
    /** @var \ArrayObject<int, MortalObj> objects of this process that the host found in a cycle by itself, and whose destructors did not run yet */
    public \ArrayObject $orphans;
    /** @var \SplObjectStorage<GeneratorRun, null> generators of this process that did not end, where only scenarios keep them: the host would drop their `finally` blocks with a cycle */
    private \SplObjectStorage $unfinished;
    /** @var list<MortalObj|Obj|GeneratorRun> objects whose destructor is due, and generators to end */
    private array $dying = [];
    /** How many more loop rounds and calls one run may make. */
    public int $fuel = 2_000_000;

    /** @var array<string, array<string, mixed>> static properties by class */
    private array $statics = [];
    /** @var array{properties: array<string, array<string, mixed>>, variables: array<string, array<string, mixed>>} what static properties and variables start with */
    private array $firstValues = ['properties' => [], 'variables' => []];
    /** @var array<string, array<string, mixed>> static variables of functions */
    private array $staticVariables = [];
    /** @var array<string, mixed> */
    private array $constants = [];
    /** @var array<string, Obj> */
    private array $cases = [];
    /** @var array<string, array<string, mixed>> initial values of properties, by class */
    private array $defaults = [];
    /** @var array<string, true> classes that were checked against what their stubs model */
    private array $verified = [];
    /** @var array<int, FunctionDef> the methods whose attributes were looked at, by object id */
    private array $attributed = [];
    /** @var array<string, true> the constants whose values are being found */
    private array $reading = [];
    /** The call whose result nothing uses. */
    private ?Expr $unused = null;
    /** @var array<string, true> `__get` and the like in progress */
    private array $guards = [];
    /** @var array<int, array<string, true>> readonly properties a `__clone` may still set */
    private array $cloning = [];
    /** @var \WeakMap<Lambda, int> numbers that tell the static variables of closures apart */
    private \WeakMap $lambdaIds;
    private int $lambdaCount = 0;
    private int $levels = 0;
    private int $depth = 0;
    private int $silence = 0;
    private bool $isShort = false;
    /** Whether the next function is called as code without strict types calls it. */
    private bool $isWeak = false;
    public readonly Types $types;
    public readonly Natives $natives;
    public readonly Dumper $dumper;

    public function __construct(public readonly Program $program, public Bridge $bridge)
    {
        // An exception would keep the arguments of all calls it passed, and so the objects that PHP destroys.
        ini_set('zend.exception_ignore_args', '1');
        $this->lambdaIds = new \WeakMap();
        $this->mortals = new \WeakMap();
        $this->orphans = new \ArrayObject();
        $this->unfinished = new \SplObjectStorage();
        $this->proxies = new \WeakMap();
        $this->types = new Types($this);
        $this->natives = new Natives($this);
        $this->dumper = new Dumper($this);
        $this->fibers = new Fibers($this);
        $this->collector = new Collector($this);
        $this->lazies = new Lazies($this);
        $this->table = new Table($this);
        $this->bufferer = new Buffers($this);
        $this->request = new Request();
    }

    public readonly Table $table;
    public readonly Buffers $bufferer;

    public readonly Lazies $lazies;

    public readonly Fibers $fibers;
    public readonly Collector $collector;
    /** What belongs to the calls that are running, and so to a fiber, with what a new one begins with. */
    private const array OF_STACK = ['current' => null, 'running' => [], 'levels' => 0, 'depth' => 0, 'silence' => 0, 'reporting' => E_ALL, 'isShort' => false, 'isWeak' => false, 'unused' => null, 'returnsReference' => false, 'wantsPlace' => false, 'placeCall' => null, 'place' => null];

    /** @return array<string, mixed> what a fiber needs to go on */
    public function leaveStack(): array
    {
        $stack = [];
        foreach (self::OF_STACK as $name => $_) {
            $stack[$name] = $this->$name;
        }
        return $stack;
    }

    /** @param array<string, mixed> $stack */
    public function enterStack(array $stack): void
    {
        foreach (self::OF_STACK as $name => $first) {
            $this->$name = $stack[$name] ?? $first;
        }
    }

    /** What declares classes on the command line. */
    private ?Linker $linker = null;
    /** What limits writing through references, on the command line. */
    public ?TypedReferences $held = null;

    /** @var (\Closure(FunctionDef, Obj): mixed)|null what a method of an interface returns when nothing implements it */
    public ?\Closure $standIn = null;

    /** The line of the last `return` that ran, which is that of the outermost call that has one. */
    public ?int $returnLine = null;

    /** @var \WeakMap<Obj, int> numbers for the objects of a process that asks for them */
    private \WeakMap $identities;
    private int $identity = 0;

    /** A number that no other object of the process has or had, and the same each time it runs. */
    public function countObject(Obj $object): int
    {
        return $this->identities[$object] ??= ++$this->identity;
    }

    /** @var array<string, array{mixed}> what a cache of the system holds, which is there before any process starts */
    private array $kept = [];
    /** @var array<string, int> how many questions this process had asked when it did not find it */
    private array $missed = [];
    private int $asked = 0;
    /** The same, of earlier runs. */
    private ?KeptValues $shelf = null;

    /**
     * Asks the world outside of the process.
     *
     * @param list<mixed> $arguments
     */
    public function ask(string $operation, array $arguments): mixed
    {
        // A reading of the clock is not one: a log is read past those that are not made any more.
        $this->asked += (int) ($operation !== 'now');
        return $this->bridge->call($operation, $arguments, $this);
    }

    /** A method whose first call is remembered: it tells an adapter what the framework does not. */
    public ?FunctionDef $watched = null;
    /** @var array<int|string, mixed>|null */
    public ?array $watchedArguments = null;

    /** @var array<string, list<Obj>> the objects of some classes, for an adapter that asks what the framework made */
    public array $tracked = [];

    /**
     * Forgets what the classes of the application remember, as between two requests.
     *
     * @param list<string>|null $classes only these
     */
    public function forgetStatics(?array $classes = null): void
    {
        $names = $classes === null ? null : array_map(strtolower(...), $classes);
        $isOwn = static fn (string $owner) => $names === null ? str_starts_with($owner, 'TlaPhp\\') : !in_array(strtolower(explode('::', $owner)[0]), $names, true);
        $this->statics = array_filter($this->statics, $isOwn, ARRAY_FILTER_USE_KEY);
        $this->staticVariables = array_filter($this->staticVariables, $isOwn, ARRAY_FILTER_USE_KEY);
    }

    /** Has the next run find what this one put into the caches of the system. */
    public function saveKept(): void
    {
        $this->shelf?->save();
    }

    /** @return array{mixed}|null a copy of what was kept, for this process alone */
    public function findKept(string $key): ?array
    {
        if (isset($this->kept[$key])) {
            return [World\Copier::copyValue($this->kept[$key][0], $this)];
        }
        $this->shelf ??= $this->program->isWhole ? KeptValues::open($this) : null;
        $found = $this->shelf?->find($key);
        if ($found !== null) {
            $this->kept[$key] = $found;
            return [World\Copier::copyValue($found[0], $this)];
        }
        $this->missed[$key] = $this->asked + $this->natives->tokens;
        return null;
    }

    /**
     * Keeps a value for the processes that run later, as a cache that was filled when the application was built.
     * A process must ask the same whether it finds the value or makes it, so one that took a question or a random number to make is not kept.
     */
    public function keep(string $key, mixed $value): void
    {
        if (($this->missed[$key] ?? null) === $this->asked + $this->natives->tokens) {
            $stored = World\Copier::store($value, $this);
            if ($stored !== null) {
                $this->kept[$key] = $stored;
                $this->shelf?->add($key, $stored[0]);
            }
        }
    }

    private const array SUPERGLOBALS = ['_SERVER' => true, '_ENV' => true, '_GET' => true, '_POST' => true, '_COOKIE' => true, '_FILES' => true, '_REQUEST' => true, '_SESSION' => true];
    /** @var array<string, mixed> those of the request or command that runs now, in a whole application */
    public array $superglobals = [];

    /** Makes a variable of the request that only the code that runs now names. */
    /** Whether a parameter must be given although it has a default value: one after it has none. */
    private static function isNeeded(FunctionDef $f, int $index): bool
    {
        if ($f->params[$index]->default instanceof Expr\ConstFetch && $f->params[$index]->default->name->toLowerString() === 'null' && $f->params[$index]->type !== null) {
            return false;
        }
        foreach (array_slice($f->params, $index + 1) as $param) {
            if ($param->default === null && !$param->variadic) {
                return true;
            }
        }
        return false;
    }

    public function bringGlobal(string $name): void
    {
        if (isset($this->request->late[$name]) && $this->globals !== null) {
            $this->globals->vars[$name] = $this->request->late[$name];
            unset($this->request->late[$name]);
        }
    }

    private function &superglobal(string $name): mixed
    {
        if (!array_key_exists($name, $this->superglobals)) {
            $this->superglobals[$name] = match ($name) {
                '_ENV' => $this->natives->readEnvironment(),
                '_SERVER' => $this->natives->readEnvironment() + ['PHP_SELF' => 'bin/console', 'SCRIPT_NAME' => 'bin/console', 'SCRIPT_FILENAME' => 'bin/console', 'REQUEST_TIME' => $this->isCommandLine ? time() : 1_767_225_600, 'REQUEST_TIME_FLOAT' => $this->isCommandLine ? microtime(true) : 1_767_225_600.0, 'argv' => ['bin/console'], 'argc' => 1],
                default => [],
            };
        }
        return $this->superglobals[$name];
    }

    /** Forgets everything a finished process had in memory. */
    public function reset(): void
    {
        $this->age++;
        $this->mortals = new \WeakMap();
        $this->orphans = new \ArrayObject();
        $this->unfinished = new \SplObjectStorage();
        $this->proxies = new \WeakMap();
        $this->identities = new \WeakMap();
        $this->identity = 0;
        $this->missed = [];
        $this->watchedArguments = null;
        $this->superglobals = $this->defined = $this->definedIn = $this->declared = $this->included = $this->reached = [];
        $this->autoload = null;
        $this->timezone = 'UTC';
        $this->isPage = $this->isRequest = false;
        $this->directory = null;
        $this->includePath = '.';
        $this->settings = [];
        $this->errorHandlers = $this->exceptionHandlers = [];
        $this->current = null;
        $this->statics = $this->staticVariables = $this->guards = $this->cloning = [];
        $this->dying = $this->typedReferences = [];
        $this->output = '';
        $this->fuel = 2_000_000;
        $this->depth = $this->silence = $this->levels = 0;
        $this->running = $this->buffers = [];
        $this->isShort = false;
        $this->natives->reset();
    }

    /** What belongs to the process that runs, and not to the program. */
    private const array OF_PROCESS = ['keepsXmlErrors', 'xmlErrors', 'lastXmlError', 'current', 'globals', 'running', 'constantScope', 'errorHandlers', 'reporting', 'exceptionHandlers', 'shutdowns', 'buffers', 'output', 'age', 'mortals', 'orphans', 'unfinished', 'lastError', 'proxies', 'dying', 'fuel', 'statics', 'staticVariables', 'guards', 'cloning', 'unused', 'levels', 'depth', 'silence', 'isShort', 'isWeak', 'returnLine', 'identities', 'identity', 'missed', 'asked', 'watched', 'watchedArguments', 'madeReferences', 'typedReferences', 'returnsReference', 'wantsPlace', 'placeCall', 'place', 'home', 'bridge', 'superglobals', 'defined', 'definedIn', 'declared', 'autoload', 'included', 'reached', 'timezone', 'isPage', 'directory', 'isRequest', 'includePath', 'settings'];
    /** Whether the process stopped in the middle of an operation, so that all its fibers have to stop. */
    public bool $isPaused = false;

    /** @return array<string, mixed> all that a paused process needs to go on after others ran */
    public function leaveProcess(): array
    {
        $process = [];
        foreach (self::OF_PROCESS as $name) {
            $process[$name] = $this->$name;
        }
        return $process + ['#natives' => $this->natives->leaveProcess()];
    }

    /** @param array<string, mixed> $process */
    public function enterProcess(array $process): void
    {
        $this->natives->enterProcess($process['#natives']);
        foreach (self::OF_PROCESS as $name) {
            $this->$name = $process[$name];
        }
    }

    /** @return array<string, mixed> what outlives a call besides objects: static properties and variables, and the tokens given */
    public function getStatics(): array
    {
        // One that still has its first value is the same as one that was not used yet.
        $changed = [];
        foreach (['properties' => $this->statics, 'variables' => $this->staticVariables] as $kind => $all) {
            $changed[$kind] = [];
            foreach ($all as $owner => $values) {
                foreach ($values as $name => $value) {
                    if (!array_key_exists($name, $this->firstValues[$kind][$owner] ?? []) || $this->firstValues[$kind][$owner][$name] !== $value) {
                        $changed[$kind][$owner][$name] = $value;
                    }
                }
                if (isset($changed[$kind][$owner])) {
                    ksort($changed[$kind][$owner]);
                }
            }
            ksort($changed[$kind]);
        }
        return $changed + ['tokens' => $this->natives->getTokens()];
    }

    /** Whether a static property has a value, or a default to get one from. */
    public function hasStatic(ClassDef $class, string $name): bool
    {
        $def = $class->properties[$name];
        return $def->type === null || $def->default !== null || array_key_exists($name, $this->statics[$def->class->name] ?? []);
    }

    /** @return array<string, mixed> the static properties that a class stores */
    public function getStaticsOf(string $class): array
    {
        return $this->statics[$class] ?? [];
    }

    /** @param array<string, mixed> $statics */
    public function setStatics(array $statics): void
    {
        $this->statics = $statics['properties'];
        $this->staticVariables = $statics['variables'];
        $this->natives->setTokens($statics['tokens']);
    }

    /**
     * Runs host code that calls the interpreted program, with PHP's warnings turned into Halt.
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public function guard(\Closure $do): mixed
    {
        set_error_handler(function (int $level, string $message): bool {
            if ((error_reporting() & ~4437) === 0) {
                return true; // silenced with @ by the interpreter itself
            }
            if ($this->isCommandLine && $level === E_DEPRECATED && preg_match('/^Function \w+\(\) is deprecated/', $message) === 1) {
                return true; // it was told before the call
            }
            $message = $this->natives->show($message);
            in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true) ? $this->deprecate($message) : $this->warn($message, $level);
            return true;
        });
        try {
            return $do();
        } finally {
            restore_error_handler();
        }
    }

    /** Runs a program from its first line to its end, and prints an exception that nobody catches. */
    public function runMain(string $file): void
    {
        ini_set('zend.exception_ignore_args', '1');
        Handle::start();
        $this->program->findsDeprecated = $this->program->declares = true;
        $this->linker = new Linker($this, $this->program);
        $this->program->nameFully();
        $this->held = new TypedReferences($this, $this->types);
        $zone = date_default_timezone_get();
        if ($this->isCommandLine) {
            $this->hosts = new HostObjects($this);
            $this->program->usesHost = true;
        }
        if (str_contains((string) $this->program->getText($file), 'gc_collect_cycles')) {
            $this->collector->prepare();
        }
        $this->program->hasDisk = $this->isSilent = $this->isCommandLine;
        try {
            $this->guard(function () use ($file): void {
                if ($this->isCommandLine) {
                    date_default_timezone_set($this->timezone);
                    if (!$this->untilExit(fn () => $this->settings()->start())) {
                        return;
                    }
                    $this->includePath = (string) $this->settings()->get('include_path');
                    if ($this->settings()->isOn('zend.multibyte')) {
                        $this->program->encodings = [$this->settings()->get('zend.script_encoding') ?: null, mb_internal_encoding()];
                    }
                    $this->isRequest = $this->request->isOfWeb();
                    $this->natives->input = $this->request->body;
                    $this->given = $this->request->open($this, $file);
                }
                if ($this->isCommandLine && str_contains((string) $this->program->getText($file), 'get_resources')) {
                    array_map($this->readConstant(...), ['STDIN', 'STDOUT', 'STDERR']); // PHP opens them before anything else
                }
                if ($this->isCommandLine && ($size = (int) $this->settings()->get('output_buffering')) > 0) {
                    $this->bufferer->start(null, 'default output handler', $size > 1 ? $size : 0, PHP_OUTPUT_HANDLER_STDFLAGS);
                }
                $this->untilExit(function () use ($file): void {
                    foreach (['auto_prepend_file' => null, '' => $file, 'auto_append_file' => null] as $setting => $path) {
                        $path ??= $this->isCommandLine ? (string) $this->settings()->get($setting) : '';
                        if ($path !== '' && $setting !== '') {
                            $path = $this->natives->call('stream_resolve_include_path', [$path], false) ?: $path;
                        }
                        $path === '' || $this->includeFile($path);
                    }
                });
                $this->hasBegun = true;
                while ($this->shutdowns !== []) {
                    [$callback, $args] = array_shift($this->shutdowns);
                    if (!$this->untilExit(fn () => $this->callValue($callback, $args))) {
                        $this->shutdowns = [];
                    }
                }
                $this->untilExit($this->leaveGlobals(...));
                while ($this->buffers !== []) {
                    $this->untilExit(fn () => $this->isCommandLine ? $this->bufferer->end() : $this->natives->call('ob_end_flush', [], false));
                }
                if ($this->isCommandLine) {
                    $this->untilExit(function (): void {
                        $this->headers()->look();
                        $this->headers()->send();
                    });
                }
                $this->untilExit(fn () => $this->natives->endDisk(false));
            });
        } finally {
            $this->natives->endDisk(true);
            $this->isOver = true;
            $this->ini?->stop();
            $this->natives->restoreLocale();
            Handle::stop();
            date_default_timezone_set($zone);
        }
    }

    /** The memory that the program may use, in bytes, while a function of the host works for it and it set a limit. */
    private ?int $memory = null;
    /** The memory that this process itself may use, in bytes, or -1. It never takes more, whatever the program sets. */
    private int $mostMemory = -1;

    /**
     * Lets a function of the host use no more memory than the program has. What the interpreter itself uses does not count,
     * so that a program can get more than PHP would give it, and never less.
     *
     * @param array<int|string, mixed> $args
     */
    public function limitMemory(array $args, \Closure $do, bool $isLarge = false): mixed
    {
        $limit = $this->isCommandLine ? (string) $this->settings()->get('memory_limit') : '128M';
        $bytes = $limit === '128M' ? 0 : (int) @ini_parse_quantity($limit);
        if ($bytes <= 0 || $this->memory !== null) {
            return $do();
        }
        // Long texts and lists have blocks of their own, which both count.
        $given = array_sum(array_map(static fn (mixed $value) => match (true) {
            is_string($value) && strlen($value) >= 1 << 21 => strlen($value),
            is_array($value) && count($value) > 1 << 16 => 16 << strlen(decbin(count($value) - 1)),
            default => 0,
        }, $args));
        $filling = $isLarge || array_filter($args, static fn (mixed $value) => is_string($value) ? strlen($value) >= 1 << 16 : is_array($value) && count($value) >= 1 << 12) !== [] ? self::fillMemory() : [];
        $used = memory_get_usage(true);
        $most = (int) ini_parse_quantity((string) ini_get('memory_limit'));
        $wanted = max($used, $used + $bytes - $given);
        // What a program keeps counts as used here, so without this one that goes on in a loop would take all the memory of the machine.
        $isLess = $most > 0 && $wanted > $most;
        $before = (string) @ini_set('memory_limit', (string) ($isLess ? max($used, $most) : $wanted));
        [$this->memory, $this->mostMemory] = [$isLess ? null : $bytes, $most > 0 ? $most : -1];
        try {
            return $do();
        } finally {
            $this->memory = null;
            ini_set('memory_limit', $before);
            unset($filling);
        }
    }

    /**
     * Takes what is free in the blocks that the interpreter has already, which a program would not have.
     *
     * @return list<string>
     */
    private static function fillMemory(): array
    {
        gc_mem_caches();
        $filling = [];
        $used = memory_get_usage(true);
        foreach ([1 << 18, 1 << 15, 1 << 12] as $size) {
            for ($count = 0; $count < 4096; $count++) {
                $filling[] = str_repeat('x', $size - 32);
                if (memory_get_usage(true) !== $used) {
                    array_pop($filling);
                    gc_mem_caches();
                    break;
                }
            }
        }
        return $filling;
    }

    /** Runs what the program itself does while a function of the host works for it: there the interpreter uses memory of its own. */
    public function withoutLimit(\Closure $do): mixed
    {
        if ($this->memory === null) {
            return $do();
        }
        [$bytes, $this->memory] = [$this->memory, null];
        $before = (string) ini_set('memory_limit', (string) ($this->mostMemory > 0 ? max($this->mostMemory, memory_get_usage(true)) : -1));
        try {
            return $do();
        } finally {
            @ini_set('memory_limit', (string) max((int) $before, memory_get_usage(true)));
            $this->memory = $bytes;
        }
    }

    /** What a program still does when the host ended because a function needed too much memory. Says whether that was so. */
    public function endForMemory(): bool
    {
        $message = error_get_last()['message'] ?? '';
        if (!str_starts_with($message, 'Possible integer overflow in memory allocation') && ($this->memory === null || !str_starts_with($message, 'Allowed memory size of '))) {
            return false;
        }
        ini_set('memory_limit', (string) ($this->mostMemory > 0 ? max($this->mostMemory, memory_get_usage(true)) + (1 << 26) : -1));
        $this->untilExit(fn () => $this->fail((string) preg_replace('/^Allowed memory size of \K\d+/', (string) $this->memory, strtok($message, "\n")), level: E_ERROR));
        $this->memory = null;
        $this->guard($this->shutDown(...));
        $this->natives->endDisk(true);
        return true;
    }

    private function shutDown(): void
    {
        while ($this->shutdowns !== []) {
            [$callback, $args] = array_shift($this->shutdowns);
            if (!$this->untilExit(fn () => $this->callValue($callback, $args))) {
                $this->shutdowns = [];
            }
        }
        while ($this->buffers !== []) {
            $this->untilExit(fn () => $this->natives->call('ob_end_flush', [], false));
        }
    }

    /** Whether a file of a whole application runs as PHP runs it for a request or on the command line, with global variables of its own. */
    public bool $isPage = false;
    /** Whether it answers a request, and is not on the command line. */
    public bool $isRequest = false;
    public string $includePath = '.';
    /** @var array<string, string> what ini_set() said */
    public array $settings = [];
    /** The last exception that the program caught. */
    private ?Obj $caught = null;
    /** Whether nobody looks at what the file that is included returns. */
    private bool $isValueUnused = false;
    /** @var array<string, mixed> global variables that a file begins with */
    private array $given = [];
    /** Where the program is, when that is not the root of the project. */
    public ?string $directory = null;
    /** Where a directory is made for the files of a program on the command line, or null for that of the system. */
    public ?string $diskHome = null;
    /** @var list<string> directories whose files such a program can read, besides those of its project */
    public array $readable = [];
    /** Whether the main file ran, so that what PHP calls now has no file. */
    private bool $hasBegun = false;
    /** Whether a program on the command line printed nothing yet. */
    public bool $isSilent = false;
    private ?Headers $headers = null;

    public function headers(): Headers
    {
        return $this->headers ??= new Headers($this);
    }

    /** What a program on the command line is started with. */
    public Request $request;
    /** What it reads from php://stdin. */
    public string $standardInput = '';

    /**
     * Runs a file as a process of its own does, with what was set for it in $_GET and the others.
     *
     * @param array<string, mixed>|null $globals variables that it finds, such as $argv
     * @return array{string, ?Obj, int, ?Obj} what it wrote, the exception that nobody caught, and the status it ended with
     */
    public function runPage(string $file, string $directory, ?array $globals = null): array
    {
        $saved = [$this->buffers, $this->output, $this->globals, $this->shutdowns, $this->errorHandlers, $this->exceptionHandlers, $this->isPage, $this->directory, $this->isRequest];
        $this->isRequest = $globals === null;
        [$this->output, $this->globals, $this->shutdowns, $this->errorHandlers, $this->exceptionHandlers, $this->isPage, $this->directory] = ['', null, [], [], [], true, $directory];
        // For a request, as output_buffering does in the php.ini that PHP comes with.
        $this->buffers = $globals === null ? [['', null]] : [];
        $this->given = $globals ?? [];
        $this->defined = $this->declared = $this->included = $this->reached = $this->settings = [];
        $this->autoload = null;
        $uncaught = $this->caught = null;
        $status = 0;
        $do = function (\Closure $what) use (&$uncaught, &$status): bool {
            try {
                $what();
                return true;
            } catch (Exited $exit) {
                $status = $exit->status;
            } catch (Thrown $thrown) {
                $handler = $this->exceptionHandlers[array_key_last($this->exceptionHandlers) ?? -1] ?? null;
                if ($handler === null) {
                    $uncaught = $thrown->object;
                    $status = 255;
                    return false;
                }
                $this->exceptionHandlers = [];
                $this->caught = $thrown->object;
                try {
                    $this->callValue($handler, [$thrown->object]);
                } catch (Exited $exit) {
                    $status = $exit->status;
                } catch (Thrown $thrown) {
                    $uncaught = $thrown->object;
                }
                $status = $status === 0 ? 255 : $status;
            }
            return false;
        };
        try {
            $do(fn () => $this->includeFile($file));
            while ($this->shutdowns !== []) {
                [$callback, $args] = array_shift($this->shutdowns);
                if (!$do(fn () => $this->callValue($callback, $args))) {
                    $this->shutdowns = [];
                }
            }
            while ($this->buffers !== []) {
                $do(fn () => $this->natives->call('ob_end_flush', [], false));
            }
            $do($this->leaveGlobals(...));
        } catch (PhpSourceError|Halt $error) {
            [$this->buffers, $this->output, $this->globals, $this->shutdowns, $this->errorHandlers, $this->exceptionHandlers, $this->isPage, $this->directory, $this->isRequest] = $saved;
            throw $error;
        }
        $output = $this->output;
        [$this->buffers, $this->output, $this->globals, $this->shutdowns, $this->errorHandlers, $this->exceptionHandlers, $this->isPage, $this->directory, $this->isRequest] = $saved;
        [$caught, $this->caught] = [$this->caught, null];
        return [$output, $uncaught, $status, $caught];
    }

    /** @return bool whether it ended by itself, and not by exit() or an exception */
    private function untilExit(\Closure $do): bool
    {
        try {
            try {
                $do();
                return true;
            } catch (Thrown $thrown) {
                // One that the handler itself throws goes to the handler it set meanwhile, if any.
                while (($handler = $this->exceptionHandlers[array_key_last($this->exceptionHandlers) ?? -1] ?? null) !== null) {
                    $used = array_key_last($this->exceptionHandlers);
                    $this->exceptionHandlers[$used] = null;
                    try {
                        $this->callValue($handler, [$thrown->object]);
                        if (PHP_VERSION_ID >= 80400 && array_key_exists($used, $this->exceptionHandlers) && $this->exceptionHandlers[$used] === null) {
                            $this->exceptionHandlers[$used] = $handler;
                        }
                        return false;
                    } catch (Thrown $thrown) {
                    }
                }
                throw $thrown;
            }
        } catch (Thrown $thrown) {
            $object = $thrown->object;
            if ($this->isCommandLine && in_array($object->class, ['ParseError', 'CompileError'], true)) {
                $this->show($object->class === 'ParseError' ? E_PARSE : E_COMPILE_ERROR, $object->props['message'], (string) $object->props['file'], (int) $object->props['line'], false);
                return false;
            }
            try {
                $text = $this->callMethod($object, '__toString');
                if ($this->isCommandLine) {
                    $this->lastError = ['type' => E_ERROR, 'message' => "Uncaught {$text}\n  thrown", 'file' => (string) $object->props['file'], 'line' => (int) $object->props['line']];
                }
            } catch (Thrown $failure) {
                if (!$this->isCommandLine) {
                    throw $this->unsupported('An exception that cannot be written as text, because of ' . $failure->object->class . ', is not modelled');
                }
                $object = $failure->object;
                $text = $this->callMethod($object, '__toString');
            }
            $this->show(E_ERROR, "Uncaught {$text}\n  thrown", $object->props['file'] === '' ? 'Unknown' : (string) $object->props['file'], (int) $object->props['line']);
        } catch (Exited $exited) {
            if ($exited->isFatal) {
                // PHP runs no destructor of what there is after such an error.
                foreach ($this->mortals as $object => $_) {
                    if ($object instanceof MortalObj) {
                        $object->isDestroyed = true;
                    }
                }
                $this->dying = [];
            }
        }
        return false;
    }

    /** @var array<string, true> the global variables that something referred to: PHP does not look for objects in them when a program ends */
    private array $shared = [];

    /** Runs the destructors that are left when a program ends: of global variables that nothing else refers to, the last one first, and then of all others. */
    private function leaveGlobals(): void
    {
        $this->destroyDue();
        do {
            $isDone = true;
            foreach (array_reverse(array_keys($this->globals->vars ?? [])) as $name) {
                if (!isset($this->shared[$name]) && ($this->globals->vars[$name] ?? null) instanceof Obj) {
                    $object = \WeakReference::create($this->globals->vars[$name]);
                    unset($this->globals->vars[$name]);
                    $this->destroyDue();
                    if ($object->get() === null) {
                        $isDone = false;
                    } else {
                        $this->globals->vars[$name] = $object->get();
                    }
                }
            }
        } while (!$isDone);
        $this->destroy(true);
    }

    /** @var array{type: int, message: string, file: string, line: int, trace?: list<array<string, mixed>>}|null what error_get_last() says */
    public ?array $lastError = null;

    /** Shows what PHP says of a program on the command line, and goes on. */
    private function tell(int $level, string $message, ?array $at = null): void
    {
        $message = $this->showMessage($message);
        if ($this->home === ['Unknown', 0]) {
            $message = str_replace('ini_set(): ', 'PHP Startup: ', $message);
        }
        [$file, $line] = $at ?? $this->where();
        if ($this->handleError($level, $message, $at)) {
            return;
        }
        $this->show($level, $message, $file, $line);
        if ($level === E_USER_ERROR) {
            throw new Exited(255, true);
        }
    }

    /** Prints an error or a warning as the settings say, and keeps it for error_get_last(). */
    public function show(int $level, string $message, string $file, int $line, bool $isTraced = true): void
    {
        $settings = $this->settings();
        $last = $this->lastError;
        $isRepeated = $last !== null && $settings->isOn('ignore_repeated_errors') && $last['message'] === $message && ($settings->isOn('ignore_repeated_source') || ($last['file'] === $file && $last['line'] === $line));
        $trace = null;
        if (PHP_VERSION_ID >= 80500 && $isTraced && ($level & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) !== 0 && $settings->isOn('fatal_error_backtraces') && preg_match('/^(Uncaught |Allowed memory size of )/', $message) !== 1) {
            $trace = $this->trace(withArguments: !$settings->isOn('zend.exception_ignore_args'));
        }
        $this->lastError = ['type' => $level, 'message' => $message, 'file' => $file, 'line' => $line] + ($trace === null ? [] : ['trace' => $trace]);
        if ($isRepeated || ($this->getReporting() & $level) === 0) {
            return;
        }
        $label = match ($level) {
            E_NOTICE, E_USER_NOTICE => 'Notice',
            E_DEPRECATED, E_USER_DEPRECATED => 'Deprecated',
            E_USER_ERROR, E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR => 'Fatal error',
            E_RECOVERABLE_ERROR => 'Recoverable fatal error',
            E_PARSE => 'Parse error',
            default => 'Warning',
        };
        if ($settings->isOn('log_errors')) {
            $this->log("PHP {$label}:  {$message} in {$file} on line {$line}" . ($trace === null ? '' : "\nStack trace:\n" . $this->natives->describeTrace($trace)));
        }
        $kind = strtolower((string) $settings->get('display_errors'));
        if ($kind !== 'stderr' && $kind !== 'stdout' && !$settings->isOn('display_errors')) {
            return;
        }
        if ($settings->isOn('html_errors')) {
            $isOfFunction = preg_match('/^([\w:]+)\(.*?\)(?=: )/', $message, $match) === 1;
            if ($level === E_ERROR || $level === E_PARSE || $isOfFunction) {
                $message = htmlspecialchars($message, ENT_COMPAT | ENT_SUBSTITUTE | ENT_HTML401);
            }
            $root = (string) $settings->get('docref_root');
            if ($isOfFunction && $root !== '') {
                $name = strtolower(str_replace('_', '-', (str_contains($match[1], '::') ? '' : 'function.') . str_replace('::', '.', ltrim($match[1], '_')))) . $settings->get('docref_ext');
                $message = substr_replace($message, " [<a href='{$root}{$name}'>{$name}</a>]", strlen(htmlspecialchars($match[0], ENT_COMPAT | ENT_SUBSTITUTE | ENT_HTML401)), 0);
            }
            $text = "<br />\n<b>{$label}</b>:  {$message} in <b>{$file}</b> on line <b>{$line}</b><br />\n";
        } else {
            $text = "\n{$label}: {$message} in {$file} on line {$line}\n";
        }
        $text .= $trace === null ? '' : "Stack trace:\n" . $this->natives->describeTrace($trace) . "\n";
        if ($kind === 'stderr' && !$settings->isOn('html_errors')) {
            $this->writeError($text);
        } else {
            $this->output .= $settings->get('error_prepend_string') . $text . $settings->get('error_append_string');
            $this->bufferer->hasSizes && $this->bufferer->overflow();
        }
    }

    /** Writes to the log of errors: a file that a setting names, or else the errors of the process. */
    public function log(string $text, bool $isOfServer = false): void
    {
        $file = (string) $this->settings()->get('error_log');
        if ($file === 'syslog' && !$isOfServer) {
            throw $this->unsupported('The log of the system is not modelled');
        }
        if ($isOfServer || $file === '' || !$this->natives->disk()->log($file, $text)) {
            $this->writeError("{$text}\n");
        }
    }

    /** What goes to the errors of the process, past all buffers. */
    public function writeError(string $text): void
    {
        if ($this->buffers === []) {
            $this->output .= $text;
        } else {
            $this->buffers[0][0] .= $text;
        }
    }

    private ?Settings $ini = null;
    /** Whether date_default_timezone_set() was called. */
    public bool $hasTimezone = false;

    /** The settings of php.ini, for a program on the command line. */
    public function settings(): Settings
    {
        return $this->ini ??= new Settings($this);
    }

    /** @param array<string, string> $texts what PHP is started with, as `-d name=value` */
    public function useSettings(array $texts): void
    {
        $this->ini = new Settings($this, $texts);
    }

    /** What PHP says of another place than the one that runs. */
    public function say(int $level, string $message, string $file, int $line): void
    {
        $this->tell($level, $message, [self::showFile($file), $line]);
    }

    /** Ends the program with what PHP cannot go on after, which nothing in it can catch. */
    public function fail(string $message, ?string $file = null, ?int $line = null, int $level = E_COMPILE_ERROR): never
    {
        [$atFile, $atLine] = $this->where();
        [$file, $line, $message] = [$file === null ? $atFile : self::showFile($file), $line ?? $atLine, $this->showMessage($message)];
        $this->show($level, $message, $file, $line);
        throw new Exited(255, true);
    }

    /** What PHP only warns about. It ends the run here, unless the program has a handler that goes on, or runs as on the command line. */
    public function warn(string $message, int $level = E_WARNING, string $who = 'PHP only warns here: '): void
    {
        if ($this->isCommandLine) {
            $this->tell($level, $message);
            return;
        }
        if (!$this->handleError($level, $message) && ($this->getReporting() & $level) !== 0) {
            if ($this->program->isWhole) {
                [$file, $line] = $this->where();
                if ($this->program->isOwnFile($file)) {
                    $this->notes['PHP warns and goes on in ' . basename($file) . ":{$line}: {$message}"] = true;
                }
                return;
            }
            throw $this->halt($who . $message);
        }
    }

    public function deprecate(string $message, int $level = E_DEPRECATED): void
    {
        if ($this->isCommandLine) {
            $this->tell($level, $message);
        }
    }

    /** @param array{string, int}|null $at where it is wrong, when that is not where the program is */
    private function handleError(int $level, string $message, ?array $at = null): bool
    {
        [$handler, $mask] = $this->errorHandlers[array_key_last($this->errorHandlers) ?? -1] ?? [null, 0];
        if ($handler === null || ($mask & $level) === 0) {
            return false;
        }
        $this->errorHandlers[] = null; // it is not in use while it runs
        $used = array_key_last($this->errorHandlers);
        try {
            return $this->callValue($handler, [$level, $message, ...($at ?? $this->where())]) !== false;
        } finally {
            if (array_key_exists($used, $this->errorHandlers) && $this->errorHandlers[$used] === null) {
                array_splice($this->errorHandlers, $used, 1);
            }
        }
    }

    /** What `@` does not hide. */
    private const int FATAL = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR | E_PARSE;

    /** What error_reporting() says. */
    public function getReporting(): int
    {
        return $this->silence > 0 && !$this->isCommandLine ? $this->reporting & self::FATAL : $this->reporting;
    }

    /** The number of an object, as var_dump() shows it. */
    public function numberOf(Obj $object): int
    {
        return $object->getNumber() ?? throw $this->unsupported('The numbers of objects differ from run to run');
    }

    /**
     * @param int|null $most how many are asked for, or null for what an exception keeps: nothing, where nobody prints it
     * @return list<array<string, mixed>> the calls that are running, as Exception::getTrace() gives them
     */
    public function trace(?int $most = null, bool $withArguments = true, bool $withObjects = false, ?FiberObj $only = null): array
    {
        if (!$this->isCommandLine && $most === null) {
            return [];
        }
        $trace = [];
        $isFirst = true;
        $running = $this->running;
        $fiber = $this->fibers->active;
        $place = static function (?Scope $s): array {
            for ($top = $s; $top?->isStub === true && $top->caller?->isStub === true;) {
                $top = $top->caller;
            }
            $s = $top?->isHidden === true ? $top->caller : $s;
            while ($s !== null && $s->hasPlace) {
                $s = $s->caller;
            }
            return $s === null || $s->isStub ? [] : ['file' => self::showFile($s->function->file), 'line' => $s->line];
        };
        if ($this->constantScope !== null) {
            $at = $place($this->current);
            if ($at !== [] && array_values($at) !== $this->where()) {
                $trace[] = $at + ['function' => '[constant expression]', 'args' => []];
            }
        }
        for ($s = $this->current; $s !== null; $s = $s->caller) {
            if ($most !== null && $most > 0 && count($trace) >= $most) {
                break;
            }
            while ($running !== [] && $running[array_key_last($running)][0] === $s) {
                [, $name, $args, $class, $type] = array_pop($running) + [3 => null, 4 => '->'];
                if (!$s->isStub) {
                    // One that another function of PHP called has no place.
                    $trace[] = ($running !== [] && $running[array_key_last($running)][0] === $s ? [] : $place($s)) + ['function' => $name] + ($class === null ? [] : ['class' => $class, 'type' => $type]) + (!$withArguments || $args === null ? [] : ['args' => $class === null ? $this->natives->showArguments($name, $args) : array_values($args)]);
                }
            }
            if ($fiber !== null && $s === $fiber->base) {
                if ($only !== null) {
                    if ($fiber === $only) {
                        return $trace;
                    }
                    $trace = [];
                }
                [$running, $fiber] = [$fiber->outer, $fiber->previous];
                continue;
            }
            if (($s->caller === null && $s->include === null && $s->function->name === '') || ($s->isStub && $s->caller?->isStub === true && $s->caller !== $fiber?->base && $s->caller->function->name !== '')) {
                continue;
            }
            if ($s->isAttribute || $s->isHidden) {
                continue;
            }
            if ($s->isConstant) {
                continue;
            }
            $through = $s->through !== null && $s->through[0] === $s->caller && $s->through[2] !== null && $s->through[1] !== '__invoke';
            $frame = $through ? [] : $place($s->caller);
            if ($s->include !== null) {
                // PHP takes the name of the file from what runs in it: it only has it when code of the program was called from there.
                $isBare = $s->include === 'eval' || $trace === [] || ($isFirst && $this->isCommandLine) || (count($trace) === 1 && in_array($trace[0]['function'], ['debug_backtrace', 'debug_print_backtrace'], true) && !isset($trace[0]['class']));
                $trace[] = $frame + ($isBare ? [] : ['args' => [$s->function->file]]) + ['function' => $s->include];
                $isFirst = false;
                continue;
            }
            $isFirst = $isFirst && $s->isStub;
            $trace[] = $frame + $this->describeCall($s, $withArguments, $withObjects);
        }
        while ($running !== [] && $running[array_key_last($running)][0] === null) {
            // PHP itself called it when the program was over.
            [, $name, $args] = array_pop($running);
            $trace[] = ['function' => $name] + ($withArguments ? ['args' => $this->natives->showArguments($name, $args)] : []);
        }
        return $trace;
    }

    /** @return array<string, mixed> what a trace says of a call, without the place where it was made */
    public function describeCall(Scope $s, bool $withArguments, bool $withObjects): array
    {
        $call = ['function' => $s->function->name];
        if ($s->class !== null) {
            $call += ['class' => $s->class->name] + ($withObjects && $s->object !== null ? ['object' => $s->object] : []) + ['type' => $s->object === null ? '::' : '->'];
        }
        return $call + ($withArguments ? ['args' => $this->hideSecrets($s, $this->natives->arguments($s, true))] : []);
    }

    /**
     * What a trace shows of the arguments whose parameters have #[\SensitiveParameter].
     *
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed>
     */
    private function hideSecrets(Scope $s, array $args): array
    {
        foreach ($s->function->params as $index => $param) {
            if ($param->attrGroups === [] || self::findAttribute($param->attrGroups, 'sensitiveparameter') === null) {
                continue;
            }
            foreach ($args as $key => $value) {
                if ($key === $index || ($param->variadic && (is_string($key) || $key > $index)) || ($param->var instanceof Expr\Variable && $param->var->name === $key)) {
                    $args[$key] = $this->make($this->need('SensitiveParameterValue'), ['value' => $value]);
                }
            }
        }
        return $args;
    }

    // Errors

    /** Whether some statement made a reference, so that properties may share one. */
    public bool $madeReferences = false;
    /** @var list<array{\WeakReference<Obj>, PropertyDef, string}> properties with a type that were bound to a reference */
    private array $typedReferences = [];
    private int $rounds = 0;
    /** Whether the next block starts at the label of a goto. */
    private bool $enters = false;
    /** Whether the function that ended last returns a reference. */
    private bool $returnsReference = false;
    /** The next call is of a function that returns a reference, and its caller writes to that. */
    private bool $wantsPlace = false;
    /** The call whose result is used as a place. */
    private ?Expr $placeCall = null;
    /** @var array{mixed}|null the reference that call returned */
    private ?array $place = null;
    /** @var array<string, ClassDef> the stand-ins for classes of frameworks that the code called */
    public array $standIns = [];
    /** @var array{string, int}|null where to say something is wrong when only the framework's code is running */
    public ?array $home = null;
    /** Whether calls to other systems may fail in this scenario. */
    public bool $hasFailures = false;

    /** @return array{string, int} the file and line running now, in the project's code when it called a stub */
    public function where(): array
    {
        if ($this->constantScope !== null && $this->isCommandLine) {
            return [self::showFile($this->constantScope->function->file), $this->constantScope->line];
        }
        for ($scope = $this->current; $scope !== null; $scope = $scope->caller) {
            if (!$scope->isStub) {
                return [self::showFile($scope->function->file), $scope->line];
            }
        }
        if ($this->isCommandLine && $this->home === null && $this->current !== null) {
            return ['[no active file]', 0];
        }
        return $this->home ?? ($this->current === null ? [$this->isCommandLine ? ($this->hasBegun ? '[no active file]' : 'Unknown') : '', 0] : [$this->current->function->file, $this->current->line]);
    }

    /** The constant expression that is evaluated now, which says where PHP is, even in the functions that it calls. */
    private ?Scope $constantScope = null;

    /** @return array{string, int} the same, but the line of the application that led here when the framework does the rest */
    public function origin(): array
    {
        if ($this->program->isWhole) {
            for ($scope = $this->current; $scope !== null; $scope = $scope->caller) {
                if (!$scope->isStub && $this->program->isOwnFile($scope->function->file)) {
                    return [$scope->function->file, $scope->line];
                }
            }
        }
        return $this->where();
    }

    public function halt(string $reason): Halt
    {
        return new Halt($reason, ...$this->where());
    }

    public function unsupported(string $reason): PhpSourceError
    {
        $class = $this->current?->isStub === true ? $this->current->function->class?->name : null;
        return new PhpSourceError($reason, ...[...$this->where(), 255, $class]);
    }

    /** A service that could not be built, at the moment somebody uses it. */
    private function unusable(Obj $object): PhpSourceError
    {
        return $this->unsupported("{$object->class} cannot be built here. {$object->missing}" . $this->program->adviseBind($object->class));
    }

    /** Who has a method that an iterator around another one lacks: the innermost that it is asked of, or null for no such iterator. */
    public function findInner(ClassDef $class, Obj $object, string $name): ?Obj
    {
        while (($standIn = $this->findStandIn($class, false) ?? $this->findStandIn($class)) !== null && $standIn->isA('OuterIterator') && ($method = $standIn->getMethod('getInnerIterator')) !== null) {
            $object = $this->call($method, [], $object, $standIn);
            if (!$object instanceof Obj) {
                return null;
            }
            $class = $this->classOf($object);
            if ($class->getMethod($name) !== null || $this->findMagicCall($class, $name) !== null) {
                return $object;
            }
            // From 8.4 on the first object is named when no one has the method, not the last.
            $found = PHP_VERSION_ID < 80400 ? $object : null;
        }
        return $found ?? null;
    }

    /** What to throw when a class lacks something: an error of the code, unless a stand-in for a framework may be why. */
    private function lacking(ClassDef $class, string $what, string $message): \Throwable
    {
        $standIn = $this->findStandIn($class) ?? ($this->current?->isStub === true ? $class : null);
        return $standIn === null || ($message !== '' && $this->isUnknownToPhp($standIn, $what)) ? $this->error('Error', $message) : new PhpSourceError("{$what} is not modelled", ...[...$this->where(), 255, $standIn->name]);
    }

    /**
     * Whether a class of PHP itself does not have a member either.
     *
     * @param string $what such as `Foo::bar()`, `Foo::$bar` or `Foo::BAR`
     */
    public function isUnknownToPhp(ClassDef $class, string $what): bool
    {
        if (!$this->isCommandLine || preg_match('/::(\$?)(\w+)(\(\))?$/D', $what, $found) !== 1 || !Program::isOfPhp($class->name)) {
            return false;
        }
        return match (true) {
            $found[1] !== '' => !property_exists($class->name, $found[2]),
            isset($found[3]) => !method_exists($class->name, $found[2]),
            default => !defined("{$class->name}::{$found[2]}"),
        };
    }

    /**
     * Runs a method that the host has, as a call that traces show.
     *
     * @param array<int|string, mixed> $args
     * @param array{string, string} $of its class, and `->` or `::`
     * @param \Closure(bool): mixed $do gets whether the caller has strict types
     */
    public function runNative(string $name, array $args, array $of, \Closure $do, bool $isLenient): mixed
    {
        $this->running[] = [$this->current, $name, $args, ...$of];
        try {
            return $do(!$isLenient && $this->current?->function->isStrict === true);
        } catch (\Throwable $error) {
            throw $this->translate($error);
        } finally {
            array_pop($this->running);
        }
    }

    /** Whether what runs now was called by code with strict types: a function of PHP by the one that runs, and that one by its caller. */
    public function isCalledStrictly(): bool
    {
        $native = $this->running === [] ? null : $this->running[array_key_last($this->running)];
        if ($native !== null && $native[0] === $this->current) {
            return $this->current?->function->isStrict === true;
        }
        return $this->current?->through === null && $this->current?->caller?->function->isStrict === true;
    }

    /** An exception of PHP itself, such as a TypeError. */
    public function error(string $class, string $message): Thrown
    {
        return new Thrown($this->instantiate($this->need($class), [$this->showMessage($message)]));
    }

    /** The interpreted twin of an error the host threw while it worked for the program. */
    public function translate(\Throwable $error): \Throwable
    {
        if ($error instanceof Thrown || $error instanceof Halt || $error instanceof PhpSourceError || $error instanceof Exited || !$this->isLanguageError($error)) {
            return $error;
        }
        if (str_starts_with($error->getMessage(), 'Maximum call stack size') && !str_ends_with($error->getMessage(), 'comparison')) {
            return $this->unsupported('This calls itself too many times for the interpreter, or for ever');
        }
        if (preg_match('/\bTlaPhp\\\\Php\\\\Run\\\\/', $error->getMessage()) === 1) {
            // The interpreter itself is wrong here, and the program must not get to catch that.
            return new \LogicException($error->getMessage(), 0, $error);
        }
        $arguments = $error instanceof \Uri\WhatWg\InvalidUrlException ? [$error->getMessage(), $this->hosts?->fromHost($error->errors) ?? [], $error->getCode()] : [$error->getMessage(), $error->getCode()];
        return new Thrown($this->instantiate($this->need($error::class), $arguments));
    }

    private function isLanguageError(\Throwable $error): bool
    {
        return HostObjects::names($error) || in_array($error::class, [\Exception::class, \TypeError::class, \ValueError::class, \ArithmeticError::class, \DivisionByZeroError::class, \ArgumentCountError::class, \JsonException::class, \Error::class, \UnhandledMatchError::class, \InvalidArgumentException::class], true);
    }

    // Classes

    /** A class by its name, after asking the program's own autoloaders. */
    public function findClass(string $name): ?ClassDef
    {
        $class = $this->program->find($name);
        if ($class !== null && !$this->isCommandLine && !isset($this->included[$class->file]) && ($starters = [...$this->program->getIncludes($class), ...($this->isPage ? $this->program->getStarters($class) : [])]) !== []) {
            $this->included[$class->file] = true;
            $saved = $this->current;
            $this->current = new Scope(new FunctionDef('', $starters[0], [], null, $starters, $class->file, $class->isStrict, false), $saved);
            try {
                foreach ($starters as $starter) {
                    $this->run($starter, $this->current);
                }
            } finally {
                $this->current = $saved;
            }
        }
        $key = strtolower(ltrim($name, '\\'));
        if ($this->linker?->isPending($key) === true) {
            return null;
        }
        if ($class !== null || $this->autoload?->isEmpty() !== false || preg_match('/^[\w\\\\\x80-\xff]+$/', $name) !== 1) {
            return $class;
        }
        $written = str_starts_with($name, '\\') ? substr($name, 1) : $name;
        return $written === '' ? null : $this->autoload->find($name, $written);
    }

    /** Calls one that was given to spl_autoload_register(). */
    public function callLoader(Lambda $loader, string $name): void
    {
        [$constantScope, $this->constantScope] = [$this->constantScope, null];
        try {
            $this->callLambda($loader, [$name], true);
        } finally {
            $this->constantScope = $constantScope;
        }
    }

    /** Includes a file for the code that runs now, if it was not. */
    public function includeOnce(string $path): void
    {
        $this->includeFile($path, $this->current, true);
    }

    public function need(string $name): ClassDef
    {
        $class = $this->findClass($name);
        if ($class === null && Program::isOfPhp($name)) {
            throw $this->unsupported("The class {$name} of PHP is not modelled");
        }
        if ($class === null && $this->isCommandLine) {
            throw $this->error('Error', "Class \"{$name}\" not found");
        }
        if ($class === null && PHP_VERSION_ID < 80400 && strcasecmp(ltrim($name, '\\'), HostObjects::NUMBER) === 0) {
            throw $this->unsupported("The class {$name} came with PHP 8.4, and this is PHP " . PHP_VERSION . ', whose classes the code gets here. Run TLA-PHP with the PHP of the application');
        }
        if ($class === null) {
            throw $this->unsupported("The class {$name} was not found" . ($this->program->isFrameworkName($name) ? '; the framework adapters do not model it' : '') . $this->program->adviseBind($name));
        }
        return $class;
    }

    /**
     * Checks a class when there is an object of it or a method of it runs, and not when it is only found: what a
     * scenario does not use can be anything. Refuses members by which it changes what a stub does without the stub knowing.
     */
    private function verify(ClassDef $class): void
    {
        $this->verified[$class->name] = true;
        if ($class->isStub) {
            return;
        }
        for ($one = $class; $one !== null && !$one->isStub; $one = $one->parent) {
            foreach (AttributeRules::check($this->program, $one) as $note) {
                $this->notes[$note] = true;
            }
        }
        $names = [];
        for ($parent = $class->parent; $parent !== null; $parent = $parent->parent) {
            if ($parent->isStub && isset($parent->constants['NOT_MODELLED'])) {
                $names = [...$names, ...(array) $this->classConstant($parent, 'NOT_MODELLED')];
            }
        }
        for ($parent = $class->parent; $parent !== null; $parent = $parent->parent) {
            if ($parent->isStub && isset($parent->constants['INTERNAL'])) {
                $names = [...$names, ...(array) $this->classConstant($parent, 'INTERNAL')];
            }
        }
        foreach ($class->traits as $trait) {
            $trait = $this->program->find($trait);
            if ($trait !== null && $trait->isStub && isset($trait->constants['NOT_MODELLED'])) {
                $names = [...$names, ...(array) $this->classConstant($trait, 'NOT_MODELLED')];
            }
        }
        foreach ($names as $name) {
            $name = (string) $name;
            $property = $name[0] === '$' ? ($class->properties[substr($name, 1)] ?? null) : null;
            $method = $name[0] === '$' ? null : $class->getMethod($name);
            if (($property !== null && !$property->class->isStub) || ($method !== null && $method->class !== null && !$method->class->isStub)) {
                throw new PhpSourceError("{$class->shortName} declares {$name}, which the framework adapter does not model", $method->file ?? $class->file, $method?->getLine() ?? $property->line ?? $class->node->getStartLine(), 255, $this->findStandIn($class)?->name);
            }
        }
    }

    public function classOf(Obj $object): ClassDef
    {
        return $this->program->find($object->class) ?? throw $this->unsupported("The class {$object->class} was not found");
    }

    public function isInstance(mixed $value, string $class): bool
    {
        return $value instanceof Obj && ($this->classOf($value)->isA($class) || $this->isAlias($value, $class));
    }

    /** `DB` for a facade written without its namespace, and the like. */
    private function isAlias(Obj $value, string $class): bool
    {
        return (!str_contains($class, '\\') || $this->program->isAliased($class)) && ($found = $this->program->find($class)) !== null && $found->name !== $class && $this->classOf($value)->isA($found->name);
    }

    public function resolve(Node $name, Scope $s, bool $isNameOnly = false): ClassDef
    {
        if ($name instanceof Expr) {
            // PHP makes a name of a text that is written there; one that was worked out stays as it is.
            $value = $name instanceof Scalar\String_ ? ltrim($name->value, '\\') : $this->eval($name, $s);
            return $value instanceof Obj ? $this->classOf($value) : (is_string($value) ? $this->need($value) : throw $this->error('Error', 'Class name must be a valid object or a string'));
        }
        if (!$name instanceof Node\Name) {
            throw $this->unsupported('This class name is not supported');
        }
        $key = $name->toLowerString();
        return match ($key) {
            'self' => $s->class ?? throw $this->refuseScope($key, $s, $isNameOnly),
            'static' => $s->static ?? $s->class ?? throw $this->refuseScope($key, $s, $isNameOnly),
            'parent' => $s->class?->parent ?? throw $this->refuseScope($key, $s, $isNameOnly),
            default => $this->need($name->toString()),
        };
    }

    /** @param bool $isNameOnly whether `::class` asks for it */
    private function refuseScope(string $name, Scope $s, bool $isNameOnly): Thrown
    {
        return $this->error('Error', 'Cannot ' . ($isNameOnly ? 'use' : 'access') . " \"{$name}\" " . match (true) {
            $s->class !== null => 'when current class scope has no parent',
            $isNameOnly && !$s->isConstant && !$s->isInitial => 'in the global scope',
            default => 'when no class scope is active',
        });
    }

    /**
     * A class and the name of a member of it. PHP looks for a class that is written by its name only when it has the other name.
     *
     * @return array{ClassDef, mixed}
     */
    private function resolveMember(Node $class, Node $name, Scope $s): array
    {
        if (!$name instanceof Expr) {
            return [$this->resolve($class, $s), $name->toString()];
        }
        if ($class instanceof Node\Name && $this->isCommandLine) {
            $value = $this->eval($name, $s);
            return [$this->resolve($class, $s), $value];
        }
        return [$this->resolve($class, $s), $this->eval($name, $s)];
    }

    /** @param Scope|null $s the code that reads it, or null for the interpreter itself, which may read all */
    public function classConstant(ClassDef $class, string $name, ?Scope $s = null, ?string $written = null, bool $isMarked = false): mixed
    {
        if ($s !== null && $class->isEnum() && $class->isA('BackedEnum') && $this->isCommandLine && !isset($this->checkedEnums[$class->name])) {
            $this->checkEnum($class);
        }
        if (array_key_exists($name, $class->cases)) {
            return $this->case($class, $name, $s !== null);
        }
        [$expr, $owner, $node] = $class->constants[$name] ?? throw $this->lacking($class, "{$class->name}::{$name}", 'Undefined constant ' . ($written ?? $class->name) . "::{$name}");
        $key = "{$owner->name}::{$name}";
        if ($s !== null && $node->isPrivate() && $s->class !== $owner && $class !== $owner && $this->isCommandLine) {
            throw $this->error('Error', "Undefined constant {$class->name}::{$name}");
        }
        if ($s !== null && !$node->isPublic() && $s->class !== $owner && ($node->isPrivate() || !$this->sharesConstant($owner, $name, $s->class))) {
            throw $this->error('Error', 'Cannot access ' . ($node->isPrivate() ? 'private' : 'protected') . " constant {$class->name}::{$name}");
        }
        if ($s !== null && $node->attrGroups !== [] && !isset($this->reading[$key]) && !isset($this->telling[$key])) {
            $this->tellDeprecated($node->attrGroups, "Constant {$owner->name}::{$name}", $owner, $key);
        }
        if (!array_key_exists($key, $this->constants)) {
            if (isset($this->reading[$key])) {
                throw $this->error('Error', "Cannot declare self-referencing constant " . ($written ?? $owner->name) . "::{$name}");
            }
            // Only the use of a constant in the value of another one, or constant(), marks it.
            $marks = !$this->isCommandLine || $isMarked || $s?->isConstant === true;
            if ($marks) {
                $this->reading[$key] = true;
            }
            try {
                $value = $this->constantExpression($expr, $owner);
            } finally {
                if ($marks) {
                    unset($this->reading[$key]);
                }
            }
            if ($node->type !== null) {
                [$fits, $value] = $this->types->convert($node->type, $value, true, $owner, $class);
                if (!$fits) {
                    throw $this->error('TypeError', 'Cannot assign ' . Types::nameOf($value) . " to class constant {$owner->name}::{$name} of type " . Types::write($node->type));
                }
            }
            $this->constants[$key] = $value;
        }
        return $this->constants[$key];
    }

    /**
     * Whether the file that runs now has yet to declare a function, as in `if (!function_exists('f')) { function f() {} f(); }`.
     * In an application, where functions are found when they are named, this is all that depends on when they are declared.
     */
    public function isYetToDeclare(string $name): bool
    {
        $function = $this->current?->function;
        if ($this->isCommandLine || $function === null || $function->name !== '' || isset($this->reached[strtolower(ltrim($name, '\\'))])) {
            return false;
        }
        $found = $this->program->findFunction($name);
        if ($found === null || $found->file !== $function->file) {
            return false;
        }
        foreach ($this->program->getIncluded($found->file)[0] as $statement) {
            if (in_array($found->node, $statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement], true)) {
                return false; // it is there before the first line runs
            }
        }
        return true;
    }

    /** Whether there is no such function in PHP either. */
    private function isMissing(string $name): bool
    {
        return $this->isCommandLine && !function_exists($name) && !$this->natives->isKnown($name);
    }

    /** Stops for the name of a function that PHP has and this interpreter does not: PHP would call it. */
    public function refuseMissing(mixed $callee): null
    {
        return is_string($callee) && function_exists($callee) && (new \ReflectionFunction($callee))->isInternal() || (is_string($callee) && Natives::isOff($callee)) ? throw $this->unsupported('The function ' . ltrim($callee, '\\') . '() is not modelled') : null;
    }

    public function canReadConstant(ClassDef $class, string $name, ?Scope $s): bool
    {
        [, $owner, $node] = $class->constants[$name];
        return $node->isPublic() || $s?->class === $owner || (!$node->isPrivate() && $this->sharesConstant($owner, $name, $s?->class));
    }

    private function sharesConstant(ClassDef $owner, string $name, ?ClassDef $scope): bool
    {
        for ($class = $owner; $class !== null && isset($class->constants[$name]) && !$class->constants[$name][2]->isPrivate(); $class = $class->parent) {
            if ($scope?->isA($class->name) === true) {
                return true;
            }
        }
        return $scope !== null && $owner->isA($scope->name);
    }

    /**
     * Says what PHP says about the use of something with #[\Deprecated].
     *
     * @param array<Node\AttributeGroup> $groups
     * @param string|null $key what is being read, to say nothing about it meanwhile
     */
    private function tellDeprecated(array $groups, string $what, ?ClassDef $class, ?string $key = null, ?string $file = null, ?bool $isStrict = null): void
    {
        $attribute = $this->isCommandLine ? self::findAttribute($groups, 'deprecated') : null;
        if ($attribute === null || PHP_VERSION_ID < 80400) {
            return;
        }
        if ($class?->isStub === true) {
            [$since, $message] = [$attribute->args[0]->value->value ?? '', $attribute->args[1]->value->value ?? ''];
            if (version_compare(PHP_VERSION, $since, '>=')) {
                $this->deprecate("{$what} is deprecated since {$since}, {$message}");
            }
            return;
        }
        if ($key !== null) {
            $this->telling[$key] = true;
        }
        try {
            $object = $this->makeAttribute($attribute, $class, $file, $isStrict);
        } finally {
            if ($key !== null) {
                unset($this->telling[$key]);
            }
        }
        ['message' => $message, 'since' => $since] = $object->props;
        $this->deprecate("{$what} is deprecated" . ($since === null || $since === '' ? '' : " since {$since}") . ($message === null || $message === '' ? '' : ", {$message}"), E_USER_DEPRECATED);
    }

    /** @param array<Node\AttributeGroup> $groups */
    private static function findAttribute(array $groups, string $name): ?Node\Attribute
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->toLowerString() === $name) {
                    return $attribute;
                }
            }
        }
        return null;
    }

    /** @var array<string, true> what is deprecated and being read by its own message */
    private array $telling = [];

    public function makeAttribute(Node\Attribute $attribute, ?ClassDef $class, ?string $file = null, ?bool $isStrict = null): Obj
    {
        $file ??= $class->file ?? $this->current?->function->file ?? '';
        $scope = new Scope(new FunctionDef('', $attribute, [], null, [], $file, $isStrict ?? $class?->isStrict ?? false, false, false, $class), $this->current, null, $class, $class);
        $scope->isAttribute = true;
        [$saved, $this->current] = [$this->current, $scope];
        try {
            $of = $this->need($attribute->name->toString());
            return $this->instantiate($of, $this->args($attribute->args, $of->getMethod('__construct'), $scope));
        } finally {
            $this->current = $saved;
        }
    }

    /** @var array<string, true> the enums whose cases have values that PHP takes */
    private array $checkedEnums = [];

    /** Works out all that an enum has, as PHP does when one of its cases is used. */
    private function checkEnum(ClassDef $class): void
    {
        $this->checkedEnums[$class->name] = true;
        $isDone = false;
        try {
            $seen = [];
            foreach ($class->node->stmts as $statement) {
                foreach ($statement instanceof Stmt\ClassConst ? $statement->consts : [] as $constant) {
                    $this->classConstant($class, $constant->name->toString());
                }
                if (!$statement instanceof Stmt\EnumCase || !$class->node instanceof Stmt\Enum_) {
                    continue;
                }
                $name = $statement->name->toString();
                $value = $this->case($class, $name)->props['value'];
                $type = $class->node->scalarType?->toLowerString();
                if (($type === 'int') !== is_int($value)) {
                    throw $this->error('TypeError', 'Enum case type ' . get_debug_type($value) . " does not match enum backing type {$type}");
                }
                if (isset($seen[$value])) {
                    throw $this->error('Error', "Duplicate value in enum {$class->name} for cases {$seen[$value]} and {$name}");
                }
                $seen[$value] = $name;
            }
            $isDone = true;
        } finally {
            if (!$isDone) {
                unset($this->checkedEnums[$class->name]);
            }
        }
    }

    public function case(ClassDef $class, string $name, bool $isRead = false): Obj
    {
        if ($isRead && $class->node instanceof Stmt\Enum_) {
            foreach ($class->node->stmts as $statement) {
                if ($statement instanceof Stmt\EnumCase && $statement->attrGroups !== [] && $statement->name->toString() === $name) {
                    $this->tellDeprecated($statement->attrGroups, "Enum case {$class->name}::{$name}", $class);
                }
            }
        }
        if (!isset($this->cases["{$class->name}::{$name}"])) {
            $value = $class->cases[$name] === null ? [] : ['value' => $this->constantExpression($class->cases[$name], $class)];
            $this->cases["{$class->name}::{$name}"] ??= new Obj($class->name, ['name' => $name] + $value);
        }
        return $this->cases["{$class->name}::{$name}"];
    }

    /**
     * Runs the top level of a file, with the variables of the code that includes it.
     * Its classes and functions are found when they are named, as all are.
     */
    /** @var (\Closure(string): list<array{string, string, int}>)|null what PHP says of a text when it compiles it, as Lint::check() */
    public ?\Closure $compiler = null;

    /**
     * Has PHP compile a file that is about to run, and ends the program where it refuses to.
     *
     * @return list<array{0: string, 1: int, 2?: bool}>|null what it only warns about, or null when nobody asked it
     */
    private function compile(string $file, bool $isCaught): ?array
    {
        $source = $this->compiler === null ? null : $this->program->getText($file) ?? $this->natives->findWritten($file);
        if ($source === null || $this->compiler === null) {
            return null;
        }
        $shown = self::showFile($file);
        $found = [];
        foreach (($this->compiler)($source) as [$kind, $message, $line]) {
            $message = str_replace("\1", $shown, $message);
            if ($kind === 'Parse error' && $isCaught) {
                $object = $this->instantiate($this->need('ParseError'), [$message]);
                [$object->props['file'], $object->props['line']] = [$shown, $line];
                throw new Thrown($object);
            }
            if ($isCaught && $message === 'Encoding must be a literal') {
                throw $this->error('CompileError', $message);
            }
            if ($kind === 'Parse error' || $kind === 'Fatal error') {
                foreach ($found as $before) {
                    $this->say(isset($before[2]) ? E_WARNING : E_DEPRECATED, $before[0], $file, $before[1]);
                }
                $this->show($kind === 'Parse error' ? E_PARSE : E_COMPILE_ERROR, $message, $shown, $line);
                throw new Exited(255, true);
            }
            $found[] = $kind === 'Deprecated' ? [$message, $line] : [$message, $line, true];
        }
        return $found;
    }

    /** The name of a file as PHP shows it. */
    public static function showFile(string $file): string
    {
        return (string) preg_replace("/(?<=eval\\(\\)'d code)#[0-9a-f]{8}|#[0-9a-f]{8}$/", '', $file);
    }

    public function includeFile(string $file, ?Scope $from = null, bool $isOnce = false, ?string $how = null): mixed
    {
        $path = realpath($file);
        $file = $path === false ? $file : $path;
        if ($isOnce && isset($this->included[$file])) {
            return true;
        }
        if ($file === $this->program->getRoot() . '/vendor/autoload.php') {
            return $this->loadPackages($file);
        }
        $this->isValueUnused = false;
        $this->included[$file] = true;
        $compiled = $this->isCommandLine ? $this->compile($file, $from !== null) : null;
        $from === null || $this->lastResource++;
        [$statements, $isStrict] = $this->program->getIncluded($file);
        $saved = $this->current;
        $node = $statements[0] ?? new Stmt\Nop();
        $s = new Scope(new FunctionDef('', $node, [], null, $statements, $file, $isStrict, false), $saved, $from?->object, $from?->class, $from?->static);
        $s->include = $how;
        if ($from !== null) {
            $s->vars = &$from->vars;
        } elseif ($this->isCommandLine || $this->isPage) {
            $s->vars = $this->globals === null ? $this->given : $s->vars;
            $this->globals ??= $s;
        }
        $this->current = $s;
        if ($from === null && $this->isCommandLine && $node instanceof Stmt\InlineHTML && str_starts_with($node->value, '#!')) {
            // The first line only says who runs the program.
            $end = strpos($node->value, "\n");
            $statements[0] = new Stmt\InlineHTML($end === false ? '' : substr($node->value, $end + 1), $node->getAttributes());
        }
        foreach ($compiled ?? ($this->isCommandLine ? $this->program->getDeprecated($file) : []) as $found) {
            [$message, $s->line] = $found;
            if (isset($found[2])) {
                $this->warn($message);
                continue;
            }
            $this->deprecate($message);
        }
        $hoisted = [];
        try {
            if ($this->linker !== null) {
                $this->declareFunctions($statements, $file);
                $hoisted = $this->linker->hoist($statements, $file, array_column($compiled ?? [], 0));
                $this->program->numberClasses($statements, $hoisted);
            }
            // Before the first namespace there may be a declare().
            $hasNamespace = array_filter($statements, static fn (Stmt $one) => $one instanceof Stmt\Namespace_) !== [];
            foreach ($hasNamespace ? array_map(static fn (Stmt $one) => $one instanceof Stmt\Namespace_ ? $one->stmts : [$one], $statements) : [$statements] as $part) {
                $part = array_values($part);
                for ($at = 0, $count = count($part); $at < $count; $at++) {
                    $one = $part[$at];
                    $this->destroyDue();
                    $isDeclaration = $one instanceof Stmt\ClassLike || $one instanceof Stmt\Function_ || $one instanceof Stmt\Use_ || $one instanceof Stmt\GroupUse || ($one instanceof Stmt\Declare_ && $one->stmts === null) || $one instanceof Stmt\Const_ || $one instanceof Stmt\Nop;
                    if ($one instanceof Stmt\HaltCompiler) {
                        break 2;
                    }
                    if ($this->isCommandLine && (($one instanceof Stmt\ClassLike && !isset($hoisted[spl_object_id($one)])) || $one instanceof Stmt\Const_)) {
                        $this->run($one, $s);
                    }
                    $signal = $isDeclaration ? self::NORMAL : $this->run($one, $s);
                    if ($signal === self::RETURN) {
                        $from === null && $this->destroyDue();
                        return $s->return;
                    }
                    if ($signal === self::GOTO) {
                        $at = self::findLabel($part, $s) ?? $this->refuseGoto($signal, $s);
                        if (!$part[$at] instanceof Stmt\Label) {
                            $this->enters = true;
                            $at--;
                        }
                    }
                    if ($this->typedReferences !== []) {
                        $this->checkReferences();
                    }
                    if ($this->dying !== []) {
                        $this->destroy();
                    }
                    if ($this->isSilent) {
                        $this->headers()->look();
                    }
                }
            }
            return $how === 'eval' ? null : 1;
        } catch (Thrown $thrown) {
            if ($from === null && $this->isCommandLine && $this->dying !== []) {
                $this->destroy(false, $thrown); // what the statement made goes while PHP is still in it
            }
            throw $thrown;
        } finally {
            $this->current = $saved;
        }
    }

    /** Evaluates an argument of an attribute. */
    public function evaluateConstant(Expr $expr, ?ClassDef $class): mixed
    {
        return $class === null ? throw $this->unsupported('This attribute is not supported') : $this->constantExpression($expr, $class);
    }

    /** The value of a default, or of another expression that a function has in its declaration. */
    public function evaluateIn(Expr $expr, FunctionDef $function): mixed
    {
        if ($function->class !== null) {
            return $this->constantExpression($expr, $function->class);
        }
        $saved = $this->current;
        $this->current = new Scope($function, $saved);
        $this->current->isConstant = true;
        try {
            return $this->eval($expr, $this->current);
        } finally {
            $this->current = $saved;
        }
    }

    private function constantExpression(Expr $expr, ClassDef $class): mixed
    {
        if ($expr instanceof Scalar\Int_ || $expr instanceof Scalar\String_ || $expr instanceof Scalar\Float_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch && $this->isCommandLine && !$class->isStub) {
            return $this->constantFetch($expr);
        }
        $function = new FunctionDef('', $expr, [], null, [], $class->file, $class->isStrict, false, false, $class);
        $saved = $this->current;
        $savedPlace = $this->constantScope;
        $this->current = new Scope($function, $saved, null, $class, $class, null, $class->isStub);
        $this->current->isConstant = true;
        if ($this->isCommandLine && !$class->isStub) {
            $this->current->hasPlace = true;
            $this->constantScope = $this->current;
        }
        try {
            return $this->eval($expr, $this->current);
        } finally {
            $this->current = $saved;
            $this->constantScope = $savedPlace;
        }
    }

    /** @var array<string, array{string, string}> what the scenario gives instead of a class that the container of the application makes: the directory of the container, and the class, by name */
    public array $givenClasses = [];

    /** Makes what the scenario gives instead of a service: its constructor gets what the container has for a parameter of the same name. */
    private function makeStandIn(Expr\New_ $e, ClassDef $class, Scope $s): Obj
    {
        $args = $this->args($e->args, $class->getMethod('__construct'), $s);
        $given = $this->program->find($this->givenClasses[$class->name][1]) ?? throw $this->unsupported("The class {$this->givenClasses[$class->name][1]} was not found");
        $s->line = $e->getStartLine();
        $this->notes["{$given->name} is used instead of {$class->name}, as #[Bind] says"] = true;
        $constructor = $given->getMethod('__construct');
        if ($constructor === null || $constructor->class === $class->getMethod('__construct')?->class) {
            return $this->instantiate($given, $constructor === null ? [] : $args, $s);
        }
        $named = [];
        foreach ($class->getMethod('__construct')?->params ?? [] as $index => $param) {
            if (array_key_exists($index, $args)) {
                $named[$param->var->name] = $args[$index];
            }
        }
        $wanted = [];
        foreach ($constructor->params as $param) {
            if (array_key_exists($param->var->name, $named)) {
                $wanted[$param->var->name] = $named[$param->var->name];
            } elseif ($param->default === null && !$param->variadic) {
                throw $this->unsupported("#[Bind] gives {$given->shortName} instead of {$class->name}, and nothing says what \${$param->var->name} of its constructor is: the container has only what {$class->shortName} asks for. Leave the constructor out, or let it ask for the same");
            }
        }
        return $this->instantiate($given, $wanted, $s);
    }

    /** @param array<int|string, mixed> $args */
    public function instantiate(ClassDef $class, array|\Closure $args, ?Scope $s = null): Obj
    {
        $this->requireConcrete($class);
        if ($class->name === 'ReflectionClass' && is_array($args) && !$this->isCommandLine && ($object = $this->natives->getReflector()->makeAtOnce($args)) !== null) {
            return $object;
        }
        if ($class->name === 'Directory' && $class->isStub && PHP_VERSION_ID >= 80500) {
            throw $this->error('Error', 'Cannot directly construct Directory, use dir() instead');
        }
        if ($class->name === 'DeflateContext' || $class->name === 'InflateContext') {
            throw $this->error('Error', "Cannot directly construct {$class->name}, use " . strtolower(substr($class->name, 0, 7)) . '_init() instead');
        }
        $this->need($class->name);
        $object = $this->make($class, $this->getDefaults($class));
        if (!$this->destroysAtOnce && ($destructor = $class->getMethod('__destruct')) !== null) {
            $this->dying[] = $destructor->class?->isStub === true ? $object : throw $this->unsupported("{$class->shortName} has a destructor; when it would run is modelled in scenarios only");
        }
        $this->mark($object, $class);
        $constructor = $class->getMethod('__construct');
        if ($constructor === null) {
            if ($args instanceof \Closure) {
                $args = $args();
            }
            if (is_string($name = array_key_last($args))) {
                throw $this->error('Error', "Unknown named parameter \${$name}");
            }
            return $object;
        }
        if ($constructor->visibility !== 'public' && !$this->canSee($constructor->visibility, $constructor, $s?->class)) {
            if ($object instanceof MortalObj) {
                $object->isDestroyed = true;
            }
            throw $this->error('Error', "Call to {$constructor->visibility} " . ($constructor->class->name ?? $class->name) . '::__construct() from ' . ($s?->class === null ? 'global scope' : "scope {$s->class->name}"));
        }
        try {
            if ($args instanceof \Closure) {
                $line = $s->line ?? 0;
                $args = $args();
                if ($s !== null) {
                    $s->line = $line;
                }
            }
            $this->call($constructor, self::hand($args), $object, $class);
        } catch (Thrown $thrown) {
            if ($object instanceof MortalObj) {
                // An object that was never finished has no destructor to run.
                $object->isDestroyed = true;
            }
            throw $thrown;
        }
        return $object;
    }

    private function requireConcrete(ClassDef $class): void
    {
        if ($class->name === 'Closure') {
            throw $this->error('Error', 'Instantiation of class Closure is not allowed');
        }
        if ($class->name === 'Generator' && $this->isCommandLine) {
            throw $this->error('Error', 'The "Generator" class is reserved for internal use and cannot be manually instantiated');
        }
        if ($class->isAbstract()) {
            $kind = $class->node instanceof Stmt\Interface_ ? 'interface' : ($class->isEnum() ? 'enum' : ($class->node instanceof Stmt\Trait_ ? 'trait' : 'abstract class'));
            throw $this->error('Error', "Cannot instantiate {$kind} {$class->name}");
        }
    }

    /** An object whose constructor did not run yet. */
    public function allocate(ClassDef $class): Obj
    {
        $this->requireConcrete($class);
        $this->need($class->name);
        $object = $this->make($class, $this->getDefaults($class));
        $this->isCommandLine && $this->mark($object, $class);
        return $object;
    }

    /** Says in an exception where it was made. */
    private function mark(Obj $object, ClassDef $class): void
    {
        if ($class->isA('Throwable')) {
            [$object->props['file'], $object->props['line']] = $this->where();
            if ($this->isCommandLine) {
                $object->props['trace'] = $this->trace(withArguments: !$this->settings()->isOn('zend.exception_ignore_args'));
            }
        }
    }

    /** @param array<string, mixed> $props */
    public function make(ClassDef $class, array $props): Obj
    {
        if (!isset($this->verified[$class->name])) {
            if ($class->name === HostObjects::NUMBER) {
                $this->hosts ??= new HostObjects($this);
            }
            $this->updateConstants($class);
            $this->verify($class);
        }
        $object = match (true) {
            $this->destroysAtOnce && $class->getMethod('__destruct') !== null => new MortalObj($class->name, $props, $this),
            $class->name === 'Fiber' => new FiberObj($this),
            default => new Obj($class->name, $props),
        };
        if (isset($this->tracked[$class->name])) {
            $this->tracked[$class->name][] = $object;
        }
        return $object;
    }

    /** PHP works out all constants of a class before it makes an object of it, or gives one of its static properties. */
    private function updateConstants(ClassDef $class): void
    {
        foreach ($this->isCommandLine && !$class->isStub ? array_keys($class->constants) : [] as $name) {
            $this->classConstant($class, $name);
        }
        foreach ($this->isCommandLine && !$class->isStub ? $class->properties : [] as $name => $def) {
            if ($def->isStatic && $def->default !== null && !$def->default instanceof Scalar && !$def->class->isStub) {
                $this->startStatic($def, $name);
            }
        }
    }

    public function remember(MortalObj $object): void
    {
        $this->mortals[$object] = true;
    }

    /** Nothing refers to this object any more. */
    public function bury(MortalObj|GeneratorRun $object): void
    {
        $this->dying[] = $object;
    }

    /** @return array<string, mixed> */
    public function hasDefaults(ClassDef $class): bool
    {
        return isset($this->defaults[$class->name]);
    }

    public function getDefaults(ClassDef $class): array
    {
        if (isset($this->defaults[$class->name])) {
            return $this->defaults[$class->name];
        }
        $values = [];
        foreach ($class->slots as $key => $property) {
            $name = $property->name;
            if ($property->default !== null) {
                $value = $this->constantExpression($property->default, $property->class);
                [$fits, $values[$key]] = $property->type === null ? [true, $value] : $this->types->convert($property->type, $value, true, $property->class, $class);
                if (!$fits && $this->isCommandLine) {
                    throw $this->error('TypeError', 'Cannot assign ' . Types::nameOf($value) . " to property {$property->class->name}::\${$name} of type " . Types::writeOf($property));
                }
            } elseif ($property->type === null && !self::isVirtual($property) && !($property->class->isStub && $this->isPromoted($property->class, $name))) {
                $values[$key] = null;
            }
        }
        return $this->defaults[$class->name] = $values;
    }

    private function isPromoted(ClassDef $class, string $name): bool
    {
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if (($param->flags !== 0 || $param->hooks !== []) && $param->var instanceof Expr\Variable && $param->var->name === $name) {
                return true;
            }
        }
        return false;
    }

    /** Whether code of this class may use a property. */
    public function isVisible(PropertyDef|FunctionDef $def, ?ClassDef $scope): bool
    {
        // Inside of a class its own private property hides the one of a child with the same name.
        $own = $def instanceof PropertyDef && $scope !== null && $def->class !== $scope ? $scope->properties[$def->name] ?? null : null;
        if ($own !== null && $own->visibility === 'private' && $own->class === $scope && !$own->isStatic && !$def->isStatic && $def->class->isA($scope->name)) {
            return false;
        }
        return $this->canSee($def->visibility, $def, $scope);
    }

    private function canSee(string $visibility, PropertyDef|FunctionDef $member, ?ClassDef $scope): bool
    {
        if ($visibility !== 'private' && $visibility !== 'protected') {
            return true;
        }
        $owner = $member->class;
        if ($scope === null || $owner === null) {
            return false;
        }
        if ($visibility === 'private' || $scope === $owner || $scope->isA($owner->name) || $owner->isA($scope->name)) {
            return $visibility === 'protected' || $scope === $owner;
        }
        // Two classes that inherit a protected member of one parent see each other's.
        for ($parent = $owner->parent; $parent !== null; $parent = $parent->parent) {
            $inherited = $member instanceof PropertyDef ? $parent->properties[$member->name] ?? null : ($member->name === '__construct' ? null : $parent->getMethod($member->name));
            if ($inherited === null || $inherited->visibility === 'private') {
                return false;
            }
            if ($scope->isA($parent->name)) {
                return true;
            }
        }
        return false;
    }

    // Properties

    /**
     * What the name of a property means in code of a class: its declaration, or null for one that the object has on its own, and its key in the object.
     *
     * @return array{?PropertyDef, string}
     */
    public function locate(ClassDef $class, string $name, ?ClassDef $scope): array
    {
        $def = $class->properties[$name] ?? null;
        if ($scope !== null && $scope !== $class && $class->shadowed !== [] && isset($class->shadowed["\0{$scope->name}\0{$name}"])
            && !($def !== null && !$def->isStatic && $class->shadowed["\0{$scope->name}\0{$name}"]->isStatic)) { // what an object has goes before what a class has
            return [$class->shadowed["\0{$scope->name}\0{$name}"], "\0{$scope->name}\0{$name}"];
        }
        $own = $scope === null || $scope === $class ? null : $scope->properties[$name] ?? null;
        if ($own !== null && $own !== $def && $own->isStatic && $own->visibility === 'private' && $own->class === $scope && ($def === null || $def->isStatic) && $class->isA($scope->name)) {
            return [$own, $name];
        }
        if ($def !== null && $def->visibility === 'private' && $def->class !== $class && $scope !== $def->class && !$def->isStatic) {
            // A private property of a parent is nobody else's business: here the name is free.
            return [null, "\0free\0{$name}"];
        }
        if ($def !== null && $def->visibility === 'private' && $scope !== $def->class && $def->class->isStub && $this->isUnknownToPhp($def->class, "::\${$name}")) {
            return [null, "\0free\0{$name}"];
        }
        return [$def, $class->name === '__PHP_Incomplete_Class' && $scope !== $class ? "\0free\0\0{$name}" : $name];
    }

    /** @return array<string, ?PropertyDef> the properties an object has or may have, by their keys in it and in PHP's order */
    public function listSlots(Obj $object): array
    {
        $slots = $this->classOf($object)->slots;
        foreach ($object->props as $key => $_) {
            $slots[$key] ??= null;
        }
        return $object->order === null ? $slots : array_replace(array_intersect_key($object->order, $slots), $slots);
    }

    /** @return array<int|string, array{mixed}|array{null, string}> the properties by the names that (array) gives, each with its value or, without one, with null and its type */
    public function listMembers(Obj $object, bool $readsHooks = false, bool $withHost = true, bool $isDebug = false): array
    {
        if ($readsHooks) {
            $object = $this->realize($object);
        } elseif ($object->instance !== null) {
            return ['instance' => [$object->instance]];
        }
        $this->look($object);
        $class = $this->classOf($object);
        $shown = $class->getMethod('dump_');
        $added = [];
        if ($shown?->class?->isStub === true) {
            // What PHP shows of its own classes only for debugging is in none of their properties.
            $added = !$isDebug && in_array(basename($shown->file), ['spl.php', 'php.php', 'files.php'], true) && ($shown->class->name !== 'SplFixedArray') ? [] : array_map(static fn (mixed $value) => [$value], $this->call($shown, [], $object, $class));
        } elseif ($this->hasStubProperties($class) && !str_starts_with($class->name, 'Reflection') && !$class->isA('Reflector') && !in_array($class->name, ['Attribute', 'Deprecated', 'NoDiscard'], true)) {
            throw $this->unsupported("Showing what is in {$class->name} is not supported, because its properties here are those of a stand-in");
        }
        $members = [];
        foreach ($this->listSlots($object) as $key => $def) {
            if ($def !== null && ($def->class->isStub ? $shown?->class?->isStub === true || str_ends_with($def->name, '_') : HostObjects::isFile($def->class->file))) {
                continue;
            }
            $label = $def === null ? self::plainKey($key) : match ($def->visibility) {
                'private' => "\0" . ($this->linker === null ? $this->showClass($def->class->name) : $def->class->name) . "\0{$def->name}",
                'protected' => "\0*\0{$def->name}",
                default => $def->name,
            };
            if ($readsHooks && isset($def->hooks['get'])) {
                $members[$label] = [$this->isVisible($def, $this->current?->class) ? $this->getProperty($object, $def->name, $this->current) : $this->call($def->hooks['get'], [], $object, $class)];
            } elseif (!array_key_exists($key, $object->props)) {
                if ($def?->type !== null && !self::isVirtual($def)) {
                    $members[$label] = [null, Types::show($def->type)];
                }
            } elseif (\ReflectionReference::fromArrayElement($object->props, $key) !== null) {
                $members[$label] = [&$object->props[$key]];
            } else {
                $members[$label] = [$object->props[$key]];
            }
        }
        if ($withHost && $this->hosts?->getHost($object) !== null) {
            $added = array_map(static fn (mixed $value) => [$value], $this->hosts->show($object));
        }
        if ($shown?->class?->isStub === true && $shown->class->name === 'SplFixedArray') {
            return $added + $members;
        }
        return HostObjects::join($object, $members, $added);
    }

    public static function plainKey(int|string $key): int|string
    {
        return is_string($key) && str_starts_with($key, "\0free\0") ? substr($key, 6) : $key;
    }

    public function showClass(string $name): string
    {
        if (!str_starts_with($name, 'class@') || $this->linker !== null) {
            return Program::shorten($name);
        }
        $node = $this->linker?->findPending($name) ?? $this->program->find($name)?->node;
        $first = $node instanceof Stmt\Class_ ? $node->extends ?? $node->implements[0] ?? null : null;
        return ($first?->toString() ?? 'class') . '@anonymous';
    }

    /** A message as PHP shows it: the name of a class without one ends before the place where it is written. */
    private function showMessage(string $message): string
    {
        if ($this->linker !== null) {
            return PHP_VERSION_ID < 80600 && str_contains($message, "@anonymous\0") && !str_starts_with($message, 'Uncaught ') ? (string) preg_replace('/(?<=@anonymous)\0[^\0]*?:\d+\$[0-9a-f]+/', '', $message) : $message;
        }
        return str_contains($message, 'class@') ? (string) preg_replace_callback('/(?<![\w\\\\])class@[^\s:()"]+:\d+(?:\$\w+)?/', fn (array $match) => $this->showClass($match[0]), $message) : $message;
    }

    /**
     * Refuses an argument whose name is not that of a parameter.
     *
     * @param array<int|string, mixed> $args
     */
    private function rejectUnknown(array $args, FunctionDef $f, Scope $s): void
    {
        foreach (array_keys($args) as $key) {
            if (is_string($key) && !self::any($f->params, static fn (Node\Param $param) => $param->variadic || ($param->var instanceof Expr\Variable && $param->var->name === $key))) {
                throw $s->isStub && $f->class !== null ? $this->lacking($f->class, "The argument \${$key} of {$f->getLabel()}", '') : $this->error('Error', "Unknown named parameter \${$key}");
            }
        }
    }

    /** The value of a static property. */
    public function getStatic(ClassDef $class, string $name): mixed
    {
        $fetch = new Expr\StaticPropertyFetch(new Node\Name\FullyQualified($class->name), new Node\VarLikeIdentifier($name));
        return $this->eval($fetch, new Scope($class->getMethod('__construct') ?? new FunctionDef('', $fetch, [], null, [], $class->file, true, false), $this->current, null, $class->properties[$name]->class ?? $class));
    }

    public function setStatic(ClassDef $class, string $name, mixed $value, bool $isStrict = true): void
    {
        $fetch = new Expr\StaticPropertyFetch(new Node\Name\FullyQualified($class->name), new Node\VarLikeIdentifier($name));
        $this->eval(new Expr\Assign($fetch, new Literal($value, [])), new Scope(new FunctionDef('', $fetch, [], null, [], $class->file, $isStrict, false, false, $class), $this->current, null, $class->properties[$name]->class ?? $class));
    }

    /** Fills in a lazy object when a property it does not have yet is used. */
    public function wake(Obj $object, ?string $name = null): void
    {
        if ($object->missing !== null) {
            throw $this->unusable($object);
        }
        if ($object->lazy !== null && ($name === null || (!array_key_exists($name, $object->props) && !isset($object->settled[$name])))) {
            if ($this->isCommandLine && $object->laziness !== null) {
                $this->lazies->initialize($object);
                return;
            }
            [$lazy, $props] = [$object->lazy, $object->props];
            $object->lazy = null;
            try {
                $this->callLambda($lazy, [$object], true);
                if ($object->laziness !== null) {
                    // An ordinary object from here on, but for how PHP shows a proxy.
                    if ($object->laziness === 'proxy') {
                        $this->proxies[$object] = true;
                    }
                    [$object->laziness, $object->settled, $object->staysLazy] = [null, [], false];
                }
            } catch (Thrown $thrown) {
                // It is as if nobody had asked: the next one who does tries again.
                [$object->lazy, $object->props] = [$lazy, $props];
                throw $thrown;
            }
        }
    }

    /** The object that has the properties, after they were filled in: another one than a lazy proxy. */
    public function realize(Obj $object): Obj
    {
        $this->wake($object);
        while ($object->instance !== null) {
            $object = $object->instance;
            $this->wake($object);
        }
        return $object;
    }

    /** The object that a proxy stands for, without having it made. */
    public function peek(Obj $object): Obj
    {
        while ($object->instance !== null) {
            $object = $object->instance;
        }
        return $object;
    }

    /**
     * The object that answers for a property of an initialized proxy, or null when the proxy does with its own hook or magic method.
     *
     * @param string $kind get, set, isset or unset
     */
    private function behind(Obj $object, string $name, ?Scope $s, string $kind, string $hook): ?Obj
    {
        if ($object->instance === null) {
            return null;
        }
        $isInside = isset($this->guards[spl_object_id($object->instance) . "::{$kind}::{$name}"]);
        return $isInside || !$this->isAnswered($object, $name, $s, "__{$kind}", $hook) ? $object->instance : null;
    }

    /**
     * Goes on with the object that a proxy stands for. What the magic method of the proxy asks for is not a question to that of the object.
     *
     * @template T
     * @param \Closure(Obj): T $do
     * @return T
     */
    private function passOn(Obj $proxy, Obj $instance, string $name, string $kind, \Closure $do): mixed
    {
        $guard = spl_object_id($instance) . "::{$kind}::{$name}";
        if (!isset($this->guards[spl_object_id($proxy) . "::{$kind}::{$name}"]) || isset($this->guards[$guard])) {
            return $do($instance);
        }
        $this->guards[$guard] = true;
        try {
            return $do($instance);
        } finally {
            unset($this->guards[$guard]);
        }
    }

    /** @var \WeakMap<Obj, true> the lazy proxies that were filled in */
    private \WeakMap $proxies;

    /** A lazy object without a property that still is lazy is an ordinary one. */
    public function settle(Obj $object): void
    {
        foreach ($this->listSlots($object) as $key => $def) {
            if ($def !== null && !isset($object->settled[$key]) && !self::isVirtual($def)) {
                return;
            }
        }
        [$object->lazy, $object->laziness, $object->settled, $object->staysLazy] = [null, null, [], false];
    }

    /** Gives a property its value without its hook, and without filling in a lazy object. */
    public function writeRaw(Obj $object, string $name, mixed $value, ClassDef $class): void
    {
        if ($object->lazy !== null && $this->isCommandLine) {
            // To make a value what the property takes may ask the object itself for something.
            [$def] = $this->locate($this->classOf($object), $name, $class);
            $value = $def?->type === null ? $value : $this->types->convert($def->type, $value, false, $def->class, $this->classOf($object))[1] ?? $value;
        }
        $object = $this->peek($object);
        [$lazy, $object->lazy] = [$object->lazy, null];
        try {
            [$def, $key] = $this->locate($this->classOf($object), $name, $class);
            if ($def !== null && $def->hooks !== []) {
                $object->props[$key] = $def->type === null ? $value : $this->types->convert($def->type, $value, false, $def->class, $this->classOf($object))[1] ?? $value;
            } else {
                $this->setProperty($object, $name, $value, new Scope(($this->isCommandLine ? null : $class->getMethod('__construct')) ?? new FunctionDef('', new Expr\Variable('this'), [], null, [], $class->file, !$this->isCommandLine, false), $this->current, $object, $class));
            }
        } finally {
            $object->lazy = $lazy;
        }
    }

    /** Before the properties are shown as they are, which does not fill in a lazy object. */
    private function look(Obj $object): void
    {
        if ($object->instance === null && isset($this->proxies[$object])) {
            throw $this->unsupported('PHP shows a lazy proxy with the object that it stands for: this is not supported');
        }
        if ($object->laziness === null || $object->missing !== null) {
            $this->wake($object);
        }
    }

    /** Whether a hook or a method such as `__get` answers for a property, so that asking for it does not need what a lazy object has. */
    private function isAnswered(Obj $object, string $name, ?Scope $s, string $method, string $hook): bool
    {
        $class = $this->classOf($object);
        [$def] = $this->locate($class, $name, $s?->class);
        if ($def !== null && ($def->visibility === 'public' || $this->canSee($def->visibility, $def, $s?->class))) {
            return isset($def->hooks[$hook]) && !self::isInHook($name, $object, $s);
        }
        return $class->getMethod($method) !== null && !isset($this->guards[spl_object_id($object) . '::' . substr($method, 2) . "::{$name}"]);
    }

    public function getProperty(Obj $object, string $name, ?Scope $s): mixed
    {
        if ($object->isBag && !$this->hasOwn($object, $name, $s)) {
            return $this->callMethod($object, 'offsetGet', [$name]);
        }
        if ($object->missing !== null || ($object->lazy !== null && !$this->isAnswered($object, $name, $s, '__get', 'get'))) {
            $this->wake($object, $name);
        }
        if ($this->hosts?->owns($object, $name) === true) {
            return $this->hosts->read($object, $name);
        }
        if ($object->instance !== null && ($instance = $this->behind($object, $name, $s, 'get', 'get')) !== null) {
            return $this->passOn($object, $instance, $name, 'get', fn (Obj $instance) => $this->getProperty($instance, $name, $s));
        }
        $class = $this->classOf($object);
        [$def, $key] = $this->locate($class, $name, $s?->class);
        if ($def?->isStatic === true) {
            if (!$this->canSee($def->visibility, $def, $s?->class)) {
                throw $this->error('Error', "Cannot access {$def->visibility} property {$class->name}::\${$name}");
            }
            if ($class->getMethod('__get') === null) {
                $this->warn("Accessing static property {$class->name}::\${$name} as non static", E_NOTICE);
            }
            $def = null;
        }
        $isVisible = $def === null || $def->visibility === 'public' || $this->canSee($def->visibility, $def, $s?->class);
        if ($isVisible) {
            if (isset($def->hooks['get']) && !self::isInHook($name, $object, $s)) {
                return $this->call($def->hooks['get'], [], $object, $class);
            }
            if (array_key_exists($key, $object->props)) {
                return $object->props[$key];
            }
            if ($def !== null && $def->hooks !== [] && self::isVirtual($def)) {
                throw $this->error('Error', "Property {$class->name}::\${$name} is write-only");
            }
        }
        $getter = $class->getMethod('__get');
        $guard = spl_object_id($object) . "::get::{$name}";
        if ($getter !== null && !isset($this->guards[$guard]) && ($def === null || !$isVisible || isset($object->gone[$name]))) {
            $this->guards[$guard] = true;
            try {
                $value = $this->call($getter, [$name], $object, $class);
            } finally {
                unset($this->guards[$guard]);
            }
            if ($def?->type !== null && $isVisible && $this->isCommandLine) {
                [$fits, $value] = $this->types->convert($def->type, $value, $getter->isStrict, $def->class, $class);
                if (!$fits) {
                    throw $this->error('TypeError', 'Value of type ' . Types::nameOf($value) . " returned from {$class->name}::__get() must be compatible with unset property {$def->class->name}::\${$name} of type " . Types::writeOf($def));
                }
            }
            return $value;
        }
        if (!$isVisible) {
            throw $this->error('Error', "Cannot access {$def->visibility} property {$class->name}::\${$name}");
        }
        if ($def?->type !== null) {
            throw $this->error('Error', "Typed property {$def->class->name}::\${$name} must not be accessed before initialization");
        }
        if (str_starts_with($name, "\0")) {
            throw $this->error('Error', 'Cannot access property starting with "\0"');
        }
        if (($def === null || !$this->isCommandLine) && !$class->isA('stdClass') && ($class->isStub || ($this->silence === 0 && $this->findStandIn($class, false) !== null)) && !($class->isStub && $this->isUnknownToPhp($class, "::\${$name}"))) {
            throw $this->lacking($class, "{$class->name}::\${$name}", '');
        }
        $this->warn("Undefined property: {$class->name}::\${$name}");
        return null;
    }

    /** Whether a hook of the property is what runs: it reads and writes the value itself. */
    private static function isInHook(string $name, Obj $object, ?Scope $s): bool
    {
        return $s !== null && ($s->object === $object || ($s->object?->instance !== null && $s->object->instance === $object)) && ($s->function->name === "\${$name}::get" || $s->function->name === "\${$name}::set");
    }

    /** Whether a property with hooks has no value of its own. */
    public static function isVirtual(PropertyDef $def): bool
    {
        return $def->hooks !== [] && !$def->isBacked;
    }

    /** What code can write that has no scope: a method of the interpreter, or a function of PHP. */
    private function describeScope(?Scope $s): string
    {
        return $s?->class === null ? 'global scope' : "scope {$s->class->name}";
    }

    /** Gives a property a value, and says which one it got: its type may convert it. */
    public function setProperty(Obj $object, string $name, mixed $value, ?Scope $s): mixed
    {
        if ($object->isBag && !$this->hasOwn($object, $name, $s)) {
            $this->callMethod($object, 'offsetSet', [$name, $value]);
            return $value;
        }
        if ($object->missing !== null || ($object->lazy !== null && !$this->isAnswered($object, $name, $s, '__set', 'set'))) {
            $this->wake($object, $name);
        }
        if ($this->hosts?->owns($object, $name) === true) {
            return $this->hosts->write($object, $name, $value);
        }
        if ($object->instance !== null && ($instance = $this->behind($object, $name, $s, 'set', 'set')) !== null) {
            return $this->passOn($object, $instance, $name, 'set', fn (Obj $instance) => $this->setProperty($instance, $name, $value, $s));
        }
        $class = $this->classOf($object);
        [$def, $key] = $this->locate($class, $name, $s?->class);
        if ($def?->isStatic === true) {
            if (!$this->canSee($def->visibility, $def, $s?->class)) {
                throw $this->error('Error', "Cannot access {$def->visibility} property {$class->name}::\${$name}");
            }
            if ($class->getMethod('__set') === null) {
                $this->warn("Accessing static property {$class->name}::\${$name} as non static", E_NOTICE);
            }
            $def = null;
        }
        if ($def === null) {
            if (array_key_exists($key, $object->props) && !$class->isEnum()) {
                if ($this->held !== null && $this->held->holders !== []) {
                    $value = $this->held->convert($object->props, $key, $value, $s === null || $s->function->isStrict);
                }
                return $object->props[$key] = $value;
            }
            $setter = $class->getMethod('__set');
            $guard = spl_object_id($object) . "::set::{$name}";
            if ($setter !== null && !isset($this->guards[$guard])) {
                $this->guards[$guard] = true;
                try {
                    $this->call($setter, [$name, $value], $object, $class);
                } finally {
                    unset($this->guards[$guard]);
                }
                return $value;
            }
            if ($class->isEnum() && array_key_exists($name, $object->props)) {
                throw $this->error('Error', "Cannot modify readonly property {$class->name}::\${$name}");
            }
            if ($class->isEnum() || ($class->node instanceof Stmt\Class_ && $class->node->isReadonly())) {
                throw $this->error('Error', "Cannot create dynamic property {$class->name}::\${$name}");
            }
            if (!$class->isStub && str_starts_with($class->name, 'Random\\') && in_array($class->name, self::CLOSED, true)) {
                throw $this->error('Error', "Cannot create dynamic property {$class->name}::\${$name}");
            }
            if ($class->isStub && !$class->isA('stdClass')) {
                if (in_array($class->name, self::CLOSED, true) && $this->isUnknownToPhp($class, "::\${$name}")) {
                    throw $this->error('Error', "Cannot create dynamic property {$class->name}::\${$name}");
                }
                if (!$this->isUnknownToPhp($class, "::\${$name}")) {
                    throw $this->lacking($class, "{$class->name}::\${$name}", '');
                }
            }
            if (str_starts_with($name, "\0")) {
                throw $this->error('Error', 'Cannot access property starting with "\0"');
            }
            if ($this->isCommandLine && !$this->allowsDynamic($class)) {
                $this->deprecate("Creation of dynamic property {$class->name}::\${$name} is deprecated");
            }
            return $object->props[$key] = $value;
        }
        if (!$this->canSee($def->visibility, $def, $s?->class)) {
            $setter = $class->getMethod('__set');
            $guard = spl_object_id($object) . "::set::{$name}";
            if ($setter !== null && !isset($this->guards[$guard])) {
                $this->guards[$guard] = true;
                try {
                    $this->call($setter, [$name, $value], $object, $class);
                } finally {
                    unset($this->guards[$guard]);
                }
                return $value;
            }
            throw $this->error('Error', $def->isReadonly && array_key_exists($key, $object->props) ? "Cannot modify {$def->visibility} readonly property {$def->class->name}::\${$name}" : "Cannot access {$def->visibility} property {$class->name}::\${$name}");
        }
        if ($def->class->isStub && ($name === 'name' || $name === 'class') && $s?->isStub !== true && $this->isCommandLine && $class->isA('Reflector')) {
            throw $this->error('ReflectionException', "Cannot set read-only property {$class->name}::\${$name}");
        }
        if (isset($object->gone[$name])) {
            $setter = $class->getMethod('__set');
            $guard = spl_object_id($object) . "::set::{$name}";
            if ($setter !== null && !isset($this->guards[$guard])) {
                $this->guards[$guard] = true;
                try {
                    $this->call($setter, [$name, $value], $object, $class);
                } finally {
                    unset($this->guards[$guard]);
                }
                return $value;
            }
            unset($object->gone[$name]);
        }
        if ($def->isReadonly) {
            $id = spl_object_id($object);
            if (array_key_exists($key, $object->props) && !isset($this->cloning[$id][$name])) {
                throw $this->error('Error', "Cannot modify readonly property {$def->class->name}::\${$name}");
            }
            if (($def->flags & Modifiers::VISIBILITY_SET_MASK) !== 0) {
                if (!$this->canSee($def->writeVisibility, $def, $s?->class)) {
                    throw $this->error('Error', "Cannot modify {$def->writeVisibility}(set) " . ($def->writeVisibility === 'private' ? '' : 'readonly ') . "property {$def->class->name}::\${$name} from " . $this->describeScope($s));
                }
            } elseif (!$this->canSee($def->writeVisibility === 'private' ? 'private' : 'protected', $def, $s?->class)) {
                throw $this->error('Error', (PHP_VERSION_ID < 80400 ? 'Cannot initialize readonly' : 'Cannot modify ' . ($def->writeVisibility === 'private' ? 'private' : 'protected') . '(set) readonly') . " property {$def->class->name}::\${$name} from " . $this->describeScope($s));
            }
        } elseif ($def->writeVisibility !== $def->visibility && !$this->canSee($def->writeVisibility, $def, $s?->class)) {
            throw $this->error('Error', "Cannot modify {$def->writeVisibility}(set) property {$def->class->name}::\${$name} from " . $this->describeScope($s));
        }
        if (isset($def->hooks['set']) && !self::isInHook($name, $object, $s)) {
            $this->call($def->hooks['set'], [$value], $object, $class);
            return $value;
        }
        if ($def->type !== null) {
            [$fits, $converted] = $this->types->convert($def->type, $value, $s === null || $s->function->isStrict, $def->class, $class);
            if (!$fits) {
                throw $this->error('TypeError', 'Cannot assign ' . Types::nameOf($value) . " to property {$def->class->name}::\${$name} of type " . Types::writeOf($def));
            }
            $value = $converted;
        }
        if ($def->hooks !== [] && self::isVirtual($def)) {
            throw $this->error('Error', PHP_VERSION_ID < 80600 ? "Property {$class->name}::\${$name} is read-only" : "Cannot write to get-only virtual property {$class->name}::\${$name}");
        }
        if ($def->isReadonly) {
            unset($this->cloning[spl_object_id($object)][$name]);
        }
        if ($this->held !== null && $this->held->holders !== []) {
            $value = $this->held->convert($object->props, $key, $value, $s === null || $s->function->isStrict);
        }
        return $object->props[$key] = $value;
    }

    /** Classes of PHP whose objects never get properties of their own. */
    private const array CLOSED = ['Closure', 'Generator', 'Fiber', 'WeakMap', 'WeakReference', 'SensitiveParameterValue', 'Deprecated', 'NoDiscard', 'Override', 'SensitiveParameter', 'DelayedTargetValidation', 'Random\Engine\Mt19937', 'Random\Engine\PcgOneseq128XslRr64', 'Random\Engine\Xoshiro256StarStar', 'Random\Engine\Secure', 'Random\Randomizer', 'HashContext'];

    /** Whether objects may get properties that their class does not declare, without a word of PHP. */
    public function allowsDynamic(ClassDef $class): bool
    {
        for (; $class !== null; $class = $class->parent) {
            if ($class->name === 'stdClass') {
                return true;
            }
            foreach ($class->node->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if ($attribute->name->toLowerString() === 'allowdynamicproperties') {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** @return array{ClassDef, string} the class that stores a static property, and its name */
    private function locateStatic(Expr\StaticPropertyFetch $e, Scope $s, ?string $writes = null): array
    {
        [$class, $name] = $this->resolveMember($e->class, $e->name, $s);
        $name = (string) $name;
        $def = $class->properties[$name] ?? null;
        if ($def === null || !$def->isStatic) {
            throw $this->lacking($class, "{$class->name}::\${$name}", "Access to undeclared static property {$class->name}::\${$name}");
        }
        if (!$this->canSee($def->visibility, $def, $s->class)) {
            throw $this->error('Error', "Cannot access {$def->visibility} property {$class->name}::\${$name}");
        }
        if ($writes !== null && $def->writeVisibility !== $def->visibility && !$this->canSee($def->writeVisibility, $def, $s->class)) {
            throw $this->error('Error', "Cannot {$writes} {$def->writeVisibility}(set) property {$def->class->name}::\${$name} from " . $this->describeScope($s));
        }
        if ($class->node instanceof Stmt\Trait_ && $e->class instanceof Node\Name && !in_array($e->class->toLowerString(), ['self', 'static'], true)) {
            $this->deprecate("Accessing static trait property {$class->name}::\${$name} is deprecated, it should only be accessed on a class using the trait");
        }
        if (!array_key_exists($name, $this->statics[$def->class->name] ?? [])) {
            $this->updateConstants($class);
            $this->startStatic($def, $name);
        }
        return [$def->class, $name];
    }

    /** Gives a static property its first value. */
    private function startStatic(PropertyDef $def, string $name): void
    {
        $this->statics[$def->class->name] ??= [];
        if (!array_key_exists($name, $this->statics[$def->class->name]) && ($def->default !== null || $def->type === null)) {
            $this->statics[$def->class->name][$name] = $def->default === null ? null : $this->constantExpression($def->default, $def->class);
            $this->firstValues['properties'][$def->class->name][$name] = $this->statics[$def->class->name][$name];
        }
    }

    // Calls

    /**
     * Calls a function with evaluated arguments.
     *
     * @param array<int|string, mixed> $args by position, then by name; references for parameters that take them
     */
    public function call(FunctionDef $f, array $args, ?Obj $object = null, ?ClassDef $static = null, ?Lambda $lambda = null, bool $isLenient = false): mixed
    {
        [$wantsPlace, $this->wantsPlace] = [$this->wantsPlace, false];
        [$isUnused, $this->discards, $calledAs, $this->calledAs] = [$this->discards, false, $this->calledAs, null];
        if ($f === $this->watched) {
            $this->watchedArguments ??= $args;
        }
        $this->destroyDue();
        if ($object?->missing !== null) {
            throw $this->unusable($object);
        }
        if ($isUnused && $this->isCommandLine && PHP_VERSION_ID >= 80500 && $f->class?->name === 'DateTimeImmutable' && preg_match('/^(modify|add|sub|set\w+)$/i', $f->name) === 1) {
            $this->warn("The return value of method DateTimeImmutable::{$f->name}() should either be used or intentionally ignored by casting it as (void), as DateTimeImmutable::{$f->name}() does not modify the object itself");
        }
        if ($this->hosts !== null && $f->class !== null && HostObjects::isFile($f->file)) {
            return $this->hosts->call($f, $args, $object, $static, $isLenient);
        }
        $isStandIn = $f->body === null && $object !== null && $this->standIn !== null && $this->classOf($object)->node instanceof Stmt\Interface_;
        if ($f->body === null && !$isStandIn) {
            throw $this->error('Error', "Cannot call abstract method {$f->class?->name}::{$f->name}()");
        }
        if (--$this->fuel < 0) {
            throw $this->unsupported('This does not finish: two million calls and loop rounds were made');
        }
        if (++$this->depth > self::MAX_DEPTH) {
            throw $this->unsupported('Calls are nested more than ' . self::MAX_DEPTH . ' deep here');
        }
        $caller = $this->current;
        $class = $lambda === null ? $f->class : $lambda->scope;
        $isStub = $f->isStub;
        $of = $static ?? $f->class;
        if ($of !== null && !isset($this->verified[$of->name])) {
            $this->verify($of);
        }
        if (!$isStub && $f->node instanceof Stmt\ClassMethod && !isset($this->attributed[spl_object_id($f)])) {
            $this->attributed[spl_object_id($f)] = $f;
            foreach (AttributeRules::checkMethod($this->program, $f->node, $of?->name ?? '', $f->file) as $note) {
                $this->notes[$note] = true;
            }
        }
        if ((!$isStub || ($this->isCommandLine && $caller?->isStub === false)) && ($f->node instanceof Stmt\Function_ || $f->node instanceof Stmt\ClassMethod || $f->node instanceof Node\FunctionLike) && $f->node->getAttrGroups() !== []) {
            $this->depth--;
            $name = $f->class !== null && !$f->node instanceof Expr ? "method {$f->class->name}::" . ($calledAs ?? $f->name) . '()' : "function {$f->name}()";
            $this->tellDeprecated($f->node->getAttrGroups(), ucfirst($name), $f->class, null, $f->file, $f->isStrict);
            if ($isUnused) {
                $this->tellUnused($f, $name);
            }
            $this->depth++;
        }
        $s = new Scope($f, $caller, $object, $class, $static ?? $class, $lambda, $isStub);
        $s->through = $this->running[array_key_last($this->running) ?? -1] ?? null;
        [$s->isHidden, $this->hidesCall] = [$this->hidesCall && $isStub, false];
        if ($isStub && $f->class !== null && $caller?->isStub !== true && !isset($this->standIns[$f->class->name]) && $this->program->isFrameworkName($f->class->name)) {
            $this->standIns[$f->class->name] = $f->class;
        }
        $s->wantsPlace = $wantsPlace && ($f->byRef || !$this->isCommandLine);
        if ($lambda !== null) {
            $s->vars = $lambda->bound;
            foreach ($lambda->function->node instanceof Expr\Closure ? $lambda->function->node->uses : [] as $use) {
                if ($use->byRef && is_string($use->var->name) && array_key_exists($use->var->name, $lambda->bound)) {
                    // Taken again: a reference that only the closure still has does not survive a copy of the array.
                    $s->vars[$use->var->name] = &$lambda->bound[$use->var->name];
                }
            }
        }
        try {
            $this->bind($f, $args, $s, $isLenient);
            if ($this->isCommandLine) {
                // The variables have them now: nothing else keeps what the function lets go of.
                $args = [];
                $given = [];
                $isOpen = $f->params !== [] && $f->params[count($f->params) - 1]->variadic;
                foreach (array_keys($s->args) as $index) {
                    $given[$index] = is_string($index) ? ($isOpen && !array_key_exists($index, $s->vars) ? $s->args[$index] : null) : (($index < count($f->params) && !$f->params[$index]->variadic) ? null : $s->args[$index]);
                }
                $s->args = $given;
            }
            $this->current = $s;
            if ($f->isGenerator) {
                return $this->makeGenerator($f, $s);
            }
            if ($f->node instanceof Expr\ArrowFunction) {
                $s->line = $f->node->expr->getStartLine();
                if ($f->byRef && $this->isCommandLine) {
                    $this->run(new Stmt\Return_($f->node->expr, $f->node->expr->getAttributes()), $s);
                } else {
                    $s->return = $this->eval($f->node->expr, $s);
                }
                $signal = self::RETURN;
            } elseif ($isStandIn) {
                $s->return = ($this->standIn)($f, $object);
                $signal = self::RETURN;
            } else {
                $signal = $this->block($f->body ?? [], $s);
                $this->refuseGoto($signal, $s);
                if ($f->byRef && $signal !== self::RETURN && $this->isCommandLine && $f->node !== null && !$s->isStub) {
                    $s->line = $f->node->getEndLine();
                    self::returnNothing($s);
                }
            }
            if ($s->place !== null && $f->byRef && $this->isCommandLine) {
                $s->return = $s->place[0]; // a `finally` may have written to it
            }
            if ($f->returnType !== null) {
                if (!$s->isChecked || $signal !== self::RETURN) {
                    $this->checkReturn($f, $s, $signal);
                }
                if ($s->place !== null && $s->place[0] !== $s->return && $this->isCommandLine) {
                    $s->place[0] = $s->return;
                }
            }
            if ($s->tellsReturn) {
                $this->warn('Only variable references should be returned by reference', E_NOTICE);
            }
            $this->returnsReference = $f->byRef;
            $result = $s->return;
            if ($wantsPlace) {
                $this->place = $f->byRef ? $s->place : null;
            }
        } finally {
            $this->current = $caller;
            $this->depth--;
        }
        // A closure that was made in it keeps its variables, and not what called it nor what it gave.
        $s->caller = $s->through = $s->return = null;
        if ($this->destroysAtOnce && count($this->mortals) > 0) {
            // What only this call referred to is gone before its caller goes on.
            unset($s, $args);
            if ($this->dying !== []) {
                $this->destroy();
                $this->returnsReference = $f->byRef;
            }
        }
        return $result;
    }

    /** A function that returns a reference ends without a value: PHP makes a place for it, and says so. */
    private static function returnNothing(Scope $s): void
    {
        $nothing = null;
        $s->place = [&$nothing];
        $s->tellsReturn = true;
    }

    private function checkReturn(FunctionDef $f, Scope $s, int $signal): void
    {
        $type = $f->returnType;
        if ($type instanceof Node\Identifier && in_array($type->toLowerString(), ['void', 'mixed'], true)) {
            if ($signal === self::RETURN || $type->toLowerString() === 'void') {
                return;
            }
        }
        if ($type === null) {
            return;
        }
        if ($type instanceof Node\Identifier && $type->toLowerString() === 'never') {
            throw $this->error('TypeError', "{$this->name($f)}(): never-returning " . (PHP_VERSION_ID < 80400 || $f->class === null ? 'function' : 'method') . ' must not implicitly return');
        }
        if ($signal !== self::RETURN) {
            throw $this->error('TypeError', "{$this->name($f)}(): Return value must be of type " . Types::write($type, $s->class, $s->static) . ', none returned');
        }
        [$fits, $value] = $this->types->convert($type, $s->return, $f->isStrict, $s->class, $s->static);
        if (!$fits) {
            $error = $this->error('TypeError', "{$this->name($f)}(): Return value must be of type " . Types::write($type, $s->class, $s->static) . ', ' . Types::nameOf($s->return) . ' returned');
            if ($s->discarded !== null) {
                $error->object->props['previous'] = $s->discarded;
            }
            throw $error;
        }
        $s->return = $value;
    }

    /**
     * What it calls takes the text "1" for a number or a bool: the containers of frameworks build and call without strict types.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function tick(int $every): void
    {
        if (++$this->ticks < $every) {
            return;
        }
        $this->ticks = 0;
        for ($at = 0; $at < count($this->tickers); $at++) {
            $ticker = $this->tickers[$at];
            if ($ticker->isRunning) {
                continue;
            }
            $ticker->isRunning = true;
            try {
                $this->callWeakly(fn () => $this->callLambda($ticker->callback, $ticker->arguments, true));
            } finally {
                $ticker->isRunning = false;
            }
            $now = array_search($ticker, $this->tickers, true);
            $at = $now === false ? $at - 1 : $now;
        }
    }

    public function callWeakly(\Closure $call): mixed
    {
        $this->isWeak = true;
        try {
            return $call();
        } finally {
            $this->isWeak = false;
        }
    }

    private function name(FunctionDef $f): string
    {
        return $f->class === null ? $f->name : "{$f->class->name}::{$f->name}";
    }

    /** @param array<int|string, mixed> $args */
    /** PHP counts the arguments of its own functions before it looks at them. */
    private function checkCount(FunctionDef $f, int $count, Scope $s): void
    {
        $required = 0;
        foreach ($f->params as $param) {
            $required += $param->default === null && !$param->variadic ? 1 : 0;
        }
        if ($count < $required) {
            $this->current = $s;
            throw $this->error('ArgumentCountError', "{$this->name($f)}() expects " . ($required === count($f->params) ? 'exactly' : 'at least') . " {$required} argument" . ($required === 1 ? '' : 's') . ", {$count} given");
        }
    }

    private function bind(FunctionDef $f, array $args, Scope $s, bool $isLenient): void
    {
        $caller = $s->caller;
        // PHP's own functions call back without strict types.
        $isStrict = $caller !== null && $caller->function->isStrict && !$this->isWeak && !($this->isCommandLine && $caller->isStub && !$s->isStub);
        $this->isWeak = false;
        $given = 0;
        while (array_key_exists($given, $args)) {
            $given++;
        }
        $s->args = $args;
        if ($s->isStub && $this->isCommandLine && $given === count($args) && $given < count($f->params) && $f->class !== null) {
            // PHP counts them before it looks at any.
            $required = count(array_filter($f->params, static fn (Node\Param $param) => $param->default === null && !$param->variadic));
            if ($given < $required) {
                $this->current = $s;
                throw $this->error('ArgumentCountError', "{$this->name($f)}() expects " . ($required === count($f->params) ? 'exactly' : 'at least') . " {$required} argument" . ($required === 1 ? '' : 's') . ", {$given} given");
            }
        }
        if ($given < count($args) && $this->isCommandLine) {
            $this->rejectUnknown($args, $f, $s);
        }
        if ($s->isStub && $f->params !== [] && $this->isCommandLine && $caller?->isStub !== true && array_is_list($args)) {
            $this->checkCount($f, count($args), $s);
        }
        $used = 0;
        foreach ($f->params as $index => $param) {
            $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '';
            if ($param->variadic) {
                $rest = [];
                $named = [];
                foreach (array_slice($f->params, 0, $index) as $other) {
                    $named[$other->var instanceof Expr\Variable && is_string($other->var->name) ? $other->var->name : ''] = true;
                }
                foreach ($args as $key => $value) {
                    if (is_int($key) ? $key < $index : isset($named[$key])) {
                        continue;
                    }
                    $place = is_int($key) ? $key - $index : $key;
                    if ($param->byRef) {
                        $rest[$place] = &$args[$key];
                    } else {
                        $rest[$place] = $value;
                    }
                }
                foreach ($param->type === null ? [] : $rest as $key => $value) {
                    $rest[$key] = $this->convertArgument($f, $param->type, $value, $isStrict, is_int($key) ? $index + $key + 1 : $index + 1, '', $s);
                }
                $s->vars[$name] = $rest;
                $used = count($args);
                break;
            }
            if ($index < $given) {
                $key = $index;
            } elseif (array_key_exists($name, $args)) {
                $key = $name;
            } elseif ($param->default !== null && !($this->isCommandLine && $args !== [] && !array_is_list($args) && !$s->isStub && self::isNeeded($f, $index))) {
                $saved = $this->current;
                $this->current = $s;
                $s->isInitial = true;
                $s->vars[$name] = $this->eval($param->default, $s);
                $s->isInitial = false;
                $this->current = $saved;
                if ($param->type !== null && $this->isCommandLine && ($param->default instanceof Expr\ClassConstFetch || ($param->default instanceof Expr\ConstFetch && !in_array($param->default->name->toLowerString(), ['null', 'true', 'false'], true)))) {
                    $s->vars[$name] = $this->convertArgument($f, $param->type, $s->vars[$name], $isStrict, $index + 1, $name, $s);
                } elseif (is_int($s->vars[$name]) && $param->type !== null) {
                    $s->vars[$name] = $this->types->convert($param->type, $s->vars[$name], true, $s->class, $s->static)[1];
                }
                $this->promote($param, $name, $s);
                continue;
            } else {
                $this->rejectUnknown($args, $f, $s);
                $required = count(array_filter($f->params, static fn (Node\Param $param) => $param->default === null && !$param->variadic));
                $isExact = $required === count($f->params);
                $this->current = $s;
                if ($s->isStub && $this->isCommandLine && array_is_list($args)) {
                    throw $this->error('ArgumentCountError', "{$this->name($f)}() expects " . ($isExact ? 'exactly' : 'at least') . " {$required} argument" . ($required === 1 ? '' : 's') . ', ' . count($args) . ' given');
                }
                throw $this->error('ArgumentCountError', $args !== [] && !array_is_list($args)
                    ? "{$this->name($f)}(): Argument #" . ($index + 1) . " (\${$name}) not passed"
                    : "Too few arguments to function {$this->name($f)}(), " . count($args) . ' passed' . ($caller === null || $isLenient || $caller->isStub || ($s->through !== null && $s->through[0] === $caller) ? '' : " in {$caller->function->file} on line {$caller->line}") . ' and ' . ($isExact ? 'exactly' : 'at least') . " {$required} expected");
            }
            $used++;
            if ($param->byRef) {
                $s->vars[$name] = &$args[$key];
            } else {
                unset($s->vars[$name]);
                $s->vars[$name] = $args[$key];
            }
            $isNullable = $param->default instanceof Expr\ConstFetch && $param->default->name->toLowerString() === 'null';
            if ($param->type !== null && !($s->vars[$name] === null && $isNullable) && ($this->isCommandLine || is_array($s->vars[$name]) || !$this->types->allows($param->type, $s->vars[$name], $s->class, $s->static))) {
                $s->vars[$name] = $this->convertArgument($f, $isNullable && ((($param->type instanceof Node\Identifier || $param->type instanceof Node\Name) && $param->type->toString() !== 'mixed') || $param->type instanceof Node\IntersectionType) ? new Node\NullableType($param->type, $param->type->getAttributes()) : $param->type, $s->vars[$name], $isStrict, $index + 1, $name, $s);
            }
            if ($param->flags !== 0 || $param->hooks !== []) {
                $this->promote($param, $name, $s);
            }
        }
        if ($used < count($args)) {
            $this->rejectUnknown($args, $f, $s);
            if ($s->isStub && $this->isCommandLine && !$isLenient && !$caller?->isStub && array_is_list($args) && !$f->readsAllArguments()) {
                $most = count($f->params);
                $this->current = $s;
                throw $this->error('ArgumentCountError', "{$this->name($f)}() expects " . (self::any($f->params, static fn (Node\Param $param) => $param->default !== null) ? 'at most' : 'exactly') . " {$most} argument" . ($most === 1 ? '' : 's') . ', ' . count($args) . ' given');
            }
            if ($s->isStub && !$isLenient && $f->class?->isStub === true && (!$caller?->isStub || self::isMagic($caller)) && !in_array($f->name, ['__get', '__set', '__call', '__callStatic'], true) && !$f->readsAllArguments()) {
                throw new PhpSourceError("{$f->getLabel()} is modelled with at most " . count($f->params) . ' arguments', ...[...$this->where(), 255, $f->class->name]);
            }
        }
    }

    private function promote(Node\Param $param, string $name, Scope $s): void
    {
        if (($param->flags !== 0 || $param->hooks !== []) && $s->object !== null) {
            if ($param->byRef) {
                $this->madeReferences = true;
                $this->bindReference(new Expr\PropertyFetch(new Expr\Variable('this'), $name), $s->vars[$name], $s);
                return;
            }
            $this->setProperty($s->object, $name, $s->vars[$name], $s);
        }
    }

    private function convertArgument(FunctionDef $f, Node $type, mixed $value, bool $isStrict, int $position, string $name, Scope $s): mixed
    {
        if ($s->isStub && $this->isCommandLine && $s->caller !== null && !$s->caller->isStub && (is_array($value) || is_string($value)) && $type instanceof Node\Identifier && $type->toLowerString() === 'callable') {
            // PHP finds what its own functions are to call from where they are called.
            [$inside, $this->current] = [$this->current, $s->caller];
            $lambda = $this->toLambda($value, $why);
            $this->current = $inside;
            if ($lambda !== null) {
                return $lambda->object !== null && is_string(is_array($value) ? $value[0] ?? null : $value) ? $lambda : $value;
            }
            $this->current = $s;
            throw $this->error('TypeError', "{$this->name($f)}(): Argument #{$position} (\${$name}) must be a valid callback, {$why}");
        }
        // Whether something can be called is asked from inside of the function that gets it.
        [$caller, $this->current] = [$this->current, is_array($value) ? $s : $this->current];
        if ($this->isCommandLine && is_float($value) && !$s->isStub) {
            // It is there too that PHP says that a part of a number is lost.
            [$this->current, $s->line] = [$s, $type->getStartLine()];
        }
        [$fits, $converted] = $this->types->convert($type, $value, $isStrict, $s->class, $s->static);
        $this->current = $caller;
        if ($fits) {
            return $converted;
        }
        if ($s->isStub && $value === null && !$isStrict && $this->isCommandLine && $type instanceof Node\Identifier && ($scalar = ['int' => 0, 'float' => 0.0, 'string' => '', 'bool' => false][$type->toLowerString()] ?? null) !== null) {
            $this->deprecate("{$this->name($f)}(): Passing null to parameter #{$position} (\${$name}) of type {$type->toString()} is deprecated");
            return $scalar;
        }
        if ($s->isStub && $value === null && !$isStrict && $this->isCommandLine && $type instanceof Node\UnionType && self::any($type->types, static fn (Node $one) => $one instanceof Node\Identifier && $one->toLowerString() === 'string')) {
            $this->deprecate("{$this->name($f)}(): Passing null to parameter #{$position} (\${$name}) of type " . Types::write($type, $s->class, $s->static) . ' is deprecated');
            return '';
        }
        $caller = $s->isStub ? null : $s->caller;
        $this->current = $s;
        if ($s->isStub && $this->isCommandLine && $type instanceof Node\Identifier && $type->toLowerString() === 'callable') {
            $this->toLambda($value, $why);
            throw $this->error('TypeError', "{$this->name($f)}(): Argument #{$position} (\${$name}) must be a valid callback, {$why}");
        }
        $s->line = $type->getStartLine();
        foreach ($this->isCommandLine ? array_slice($f->params, $position, preserve_keys: true) : [] as $index => $param) {
            // Those after it are not looked at any more, but a trace shows them.
            $other = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '';
            if (!$param->variadic && !array_key_exists($other, $s->vars) && array_key_exists($index, $s->args)) {
                $s->vars[$other] = $s->args[$index];
            }
        }
        throw $this->error('TypeError', ($this->isCommandLine && PHP_VERSION_ID < 80600 ? Program::shorten($this->name($f)) : $this->name($f)) . "(): Argument #{$position} " . ($name === '' ? '' : "(\${$name}) ") . 'must be of type ' . ($s->isStub ? str_replace(['array|object', 'object|array'], 'array', Types::write($type, $s->class, $s->static)) : Types::write($type, $s->class, $s->static)) . ', ' . Types::nameOf($value) . ' given' . ($caller === null || $caller->function->file === '' || ($s->through !== null && $s->through[0] === $caller) ? '' : ", called in {$caller->function->file} on line {$caller->line}"));
    }

    /**
     * Evaluates arguments, by reference where the function takes them so.
     *
     * @param array<Node\Arg|Node\VariadicPlaceholder> $nodes
     * @return array<int|string, mixed>
     */
    private function args(array $nodes, ?FunctionDef $f, Scope $s, ?string $native = null): array
    {
        $args = [];
        $takesReferences = $f !== null ? $f->takesReferences : $native !== null && $this->natives->takesReferences($native);
        foreach ($nodes as $node) {
            if (!$node instanceof Node\Arg) {
                throw $this->unsupported('This argument is not supported');
            }
            if ($node->unpack) {
                $this->spread($node->value, $args, $takesReferences, $f, $s, $native);
                continue;
            }
            $key = $node->name?->toString() ?? count($args);
            if (is_string($key)) {
                $this->checkName($key, $args, $f);
            }
            if ($takesReferences && $this->isReference($key, $f, $native)) {
                for ($base = $node->value; $base instanceof Expr\ArrayDimFetch || $base instanceof Expr\PropertyFetch; $base = $base->var);
                if ($base !== $node->value && ($base instanceof Expr\Array_ || $base instanceof Scalar || $base instanceof Expr\ConstFetch
                    || ($base instanceof Expr\FuncCall && $base->name instanceof Node\Name && $base->name->toLowerString() === 'func_get_args'))) {
                    throw $this->error('Error', 'Cannot use temporary expression in write context');
                }
                if (self::isPlace($node->value) && !($this->isCommandLine && $node->value instanceof Expr\Variable && $node->value->name === 'GLOBALS')) {
                    $args[$key] = &$this->ref($node->value, $s, true);
                    continue;
                }
                if (self::isCall($node->value) && ($native === null || !$this->natives->prefersReference($native))) {
                    $args[$key] = &$this->refCall($node->value, $s, 'Only variables should be passed by reference');
                    continue;
                }
                if ($node->value instanceof Expr\AssignRef) {
                    $args[$key] = &$this->assignReference($node->value, $s);
                    continue;
                }
                $args[$key] = $this->evalForReference($node->value, $key, $f, $s, $native);
                continue;
            }
            $args[$key] = $this->eval($node->value, $s);
        }
        return $args;
    }

    /** @param array<int|string, mixed> $args those before this name */
    private function checkName(string $name, array $args, ?FunctionDef $f): void
    {
        $isGiven = array_key_exists($name, $args);
        foreach ($f->params ?? [] as $index => $param) {
            $isGiven = $isGiven || (array_key_exists($index, $args) && !$param->variadic && $param->var instanceof Expr\Variable && $param->var->name === $name);
        }
        if ($isGiven) {
            throw $this->error('Error', "Named parameter \${$name} overwrites previous argument");
        }
    }

    private function isReference(int|string $key, ?FunctionDef $f, ?string $native): bool
    {
        return ($f !== null ? $f->findReference($key) : ($native === null ? null : $this->natives->findReference($native, $key))) !== null;
    }

    /**
     * Adds the arguments of `...$values`.
     *
     * @param array<int|string, mixed> $args
     */
    private function spread(Expr $e, array &$args, bool $takesReferences, ?FunctionDef $f, Scope $s, ?string $native): void
    {
        $values = $this->eval($e, $s);
        $source = [];
        if ($takesReferences && is_array($values) && $e instanceof Expr\Variable) {
            // As in PHP, only the elements of a variable can be written to, not those of a property.
            $source = &$this->ref($e, $s);
        }
        if (!is_array($values) && !($values instanceof Obj && $this->isInstance($values, 'Traversable'))) {
            throw $this->error('TypeError', 'Only arrays and Traversables can be unpacked' . (PHP_VERSION_ID < 80400 ? '' : ', ' . Types::nameOf($values) . ' given'));
        }
        foreach (is_array($values) ? $values : $this->iterate($values) as $name => $value) {
            if (!is_int($name) && !is_string($name)) {
                throw $this->error('Error', 'Keys must be of type int|string during argument unpacking');
            }
            $name = array_key_first([$name => 0]); // a text that is a number counts as one
            if (is_string($name)) {
                $this->checkName($name, $args, $f);
            } elseif (is_string(array_key_last($args))) {
                throw $this->error('Error', 'Cannot use positional argument after named argument during unpacking');
            }
            $key = is_string($name) ? $name : count($args);
            if (!$takesReferences || !$this->isReference($key, $f, $native)) {
                $args[$key] = $value;
            } elseif (!is_array($values)) {
                $this->warn('Cannot pass by-reference argument ' . $this->describeParameter($key, $f, $native)[1] . ' of ' . $this->describeParameter($key, $f, $native)[0] . '() by unpacking a Traversable, passing by-value instead');
                $args[$key] = $value;
            } elseif ($e instanceof Expr\Variable) {
                $args[$key] = &$source[$name];
            } else {
                $args[$key] = $value;
            }
        }
    }

    /** The value of an expression that is no variable, for a parameter that takes a reference. */
    private function evalForReference(Expr $e, int|string $key, ?FunctionDef $f, Scope $s, ?string $native): mixed
    {
        if ($native !== null && $this->natives->prefersReference($native)) {
            return $this->eval($e, $s);
        }
        if ($e instanceof Expr\AssignRef && $this->isCommandLine) {
            return $this->eval($e, $s);
        }
        if (self::isCall($e) || ($e instanceof Expr\New_ && PHP_VERSION_ID < 80600)) {
            $value = $this->eval($e, $s);
            $this->warn('Only variables should be passed by reference', E_NOTICE);
            return $value;
        }
        if ($this->isCommandLine) {
            $this->eval($e, $s);
        }
        [$name, $number, $parameter] = $this->describeParameter($key, $f, $native);
        throw $this->error('Error', "{$name}(): Argument #{$number}" . ($parameter === '' ? '' : " (\${$parameter})") . " could not be passed by reference");
    }

    /** @return array{string, int, string} the function, the position and the name of a parameter that takes a reference */
    private function describeParameter(int|string $key, ?FunctionDef $f, ?string $native): array
    {
        if ($f === null) {
            $index = $this->natives->findReference((string) $native, $key) ?? 0;
            return [ltrim((string) $native, '\\'), is_int($key) ? $key + 1 : $index + 1, $this->natives->getParameterName((string) $native, $index)];
        }
        $index = $f->findReference($key) ?? 0;
        $variable = $f->params[$index]->var;
        return [$this->name($f), is_int($key) ? $key + 1 : $index + 1, $variable instanceof Expr\Variable && is_string($variable->name) && !$f->params[$index]->variadic ? $variable->name : ''];
    }

    /** What a function of PHP does when it calls one that wants a reference, and has only a value to give. */
    public function checkGiven(array $args, ?FunctionDef $f, ?string $native, ?string $as = null): void
    {
        foreach ($args as $key => $_) {
            if ($this->isReference($key, $f, $native) && \ReflectionReference::fromArrayElement($args, $key) === null && ($native === null || !$this->natives->prefersReference($native))) {
                [$name, $number, $parameter] = $this->describeParameter($key, $f, $native);
                $this->warn(($as ?? $name) . "(): Argument #{$number}" . ($parameter === '' ? '' : " (\${$parameter})") . ' must be passed by reference, value given');
            }
        }
    }

    /** Stops when the value at hand came from a function that returns a reference, for it is only a copy here. */
    private function refuseReturned(): void
    {
        if ($this->returnsReference) {
            throw $this->unsupported('Writing to what a function returns by reference is not supported');
        }
    }

    /**
     * Gives away the arguments of a call, so that the function that makes it does not keep them alive.
     *
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed>
     */
    private static function hand(array &$args): array
    {
        $given = $args;
        $args = [];
        return $given;
    }

    private static function isCall(Expr $e): bool
    {
        return $e instanceof Expr\FuncCall || $e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall || $e instanceof Expr\StaticCall || ($e instanceof Expr\BinaryOp\Pipe && $e->right instanceof Expr\CallLike && $e->right->isFirstClassCallable());
    }

    /** The place that a call returns by reference, or else its value, after PHP's notice about that. */
    /** @param bool $isReal set to whether it did return a reference */
    private function &refCall(Expr $e, Scope $s, ?string $notice, bool &$isReal = true): mixed
    {
        if ($e instanceof Expr\BinaryOp\Pipe && $e->right instanceof Expr\CallLike) {
            // PHP makes a call of it when it compiles it.
            [$left, $e] = [$this->eval($e->left, $s), clone $e->right];
            $e->args = [new Node\Arg(new Literal($left, $e->getAttributes()), false, false, $e->getAttributes())];
        }
        [$saved, $this->placeCall, $this->place] = [$this->placeCall, $e, null];
        try {
            $value = $this->eval($e, $s);
        } finally {
            $this->placeCall = $saved;
        }
        if ($this->place !== null) {
            $this->madeReferences = true;
            $place = &$this->place[0];
            $this->place = null;
            return $place;
        }
        $isReal = false;
        if ($notice !== null) {
            $this->warn($notice, E_NOTICE);
        }
        return $value;
    }

    public static function isPlace(Expr $e): bool
    {
        return $e instanceof Expr\Variable || $e instanceof Expr\ArrayDimFetch || $e instanceof Expr\PropertyFetch || $e instanceof Expr\StaticPropertyFetch;
    }

    /**
     * A callable as a closure, or null when the value is none for the code that runs now.
     *
     * @param string|null $why what PHP says is wrong with it
     */
    public function toLambda(mixed $value, ?string &$why = null): ?Lambda
    {
        if ($value instanceof Lambda) {
            return $value;
        }
        if ($value instanceof Obj) {
            $method = $this->classOf($value)->getMethod('__invoke');
            $why = 'no array or string given';
            return $method === null ? null : new Lambda($method, [], $value, $method->class, $value->class);
        }
        if (is_string($value) && !str_contains($value, '::')) {
            $function = $this->isCommandLine && $this->natives->isOfStub($value) ? null : $this->program->findFunction($value);
            if ($function !== null) {
                return new Lambda($function);
            }
            $why = "function \"{$value}\" not found or invalid function name";
            return $this->natives->has($value) ? $this->nativeLambda($value) : null;
        }
        if (is_string($value)) {
            $at = (int) strrpos($value, '::');
            $value = [substr($value, 0, $at), substr($value, $at + 2)];
        }
        if (!is_array($value) || count($value) !== 2) {
            $why = is_array($value) ? 'array callback must have exactly two members' : 'no array or string given';
            return null;
        }
        if (!isset($value[0], $value[1]) || !is_string($value[1]) || (!is_string($value[0]) && !$value[0] instanceof Obj)) {
            $why = match (true) {
                !array_key_exists(0, $value) || !array_key_exists(1, $value) => 'array callback has to contain indices 0 and 1',
                !is_string($value[0]) && !$value[0] instanceof Obj => 'first array member is not a valid class name or object',
                default => 'second array member is not a valid method',
            };
            return null;
        }
        return $this->findCallable($value[0], $value[1], $why);
    }

    private function findCallable(Obj|string $target, string $name, ?string &$why): ?Lambda
    {
        $s = $this->current;
        $isFree = $s === null || $s->isStub; // what stands for a framework may call what it is given
        $object = $target instanceof Obj ? $target : null;
        $static = null;
        $isExact = false;
        if ($target instanceof Obj) {
            $class = $this->classOf($target);
        } else {
            $class = $this->findCallableClass($target, $s, $s?->class, $object, $static, $isExact, $why, true);
            if ($class === null) {
                return null;
            }
        }
        if (str_contains($name, '::')) {
            $first = $class;
            $at = (int) strrpos($name, '::');
            $class = $this->findCallableClass(substr($name, 0, $at), $s, $first, $object, $static, $isExact, $why, false);
            if ($class === null) {
                return null;
            }
            if (!$first->isA($class->name)) {
                $why = "class {$first->name} is not a subclass of {$class->name}";
                return null;
            }
            if (PHP_VERSION_ID >= 80200) {
                $this->deprecate("Callables of the form [\"{$first->name}\", \"{$name}\"] are deprecated");
            }
            $name = substr($name, $at + 2);
        }
        if ($class->hasEnumMethod($name)) {
            return $this->nativeLambda("enum {$class->name}::" . strtolower($name));
        }
        if (($object instanceof GeneratorObj && in_array(strtolower($name), ['current', 'key', 'next', 'valid', 'rewind', 'send', 'throw', 'getreturn'], true)) || ($object instanceof Lambda && in_array(strtolower($name), ['__invoke', 'bindto', 'call'], true))) {
            return strtolower($name) === '__invoke' && $object instanceof Lambda ? new Lambda($object->function, [], $object, $class, null, null, $object) : $this->magicLambda($class, $object, $name);
        }
        if ($class->name === 'Closure' && Closures::hasMethod($name, true)) {
            return $this->magicLambda($class, null, $name);
        }
        $method = $class->getMethod($name);
        if ($method === null && $object !== null && $this->isCommandLine && $class->getMethod('__call') === null && ($inner = $this->findInner($class, $object, $name)) !== null) {
            $object = $inner;
            $class = $this->classOf($object);
            $method = $class->getMethod($name);
        }
        $own = $isExact ? null : $s?->class?->getMethod($name);
        if ($own !== null && $own->visibility === 'private' && $own->class === $s->class && $method?->class?->isA($own->class->name)) {
            $method = $own;
        }
        $canUse = $method !== null && ($isFree || $this->canSee($method->visibility, $method, $s->class));
        if (!$canUse) {
            if ($object === null && $method === null && $s?->object !== null && $this->isCommandLine && $class->getMethod('__call') !== null && $this->classOf($s->object)->isA($class->name)) {
                $object = $s->object;
            }
            $magic = $object === null ? null : $class->getMethod('__call');
            if ($magic !== null || (!$target instanceof Obj && ($ofClass = $class->getMethod('__callStatic')) !== null && ($ofClass->body !== null || !$this->isCommandLine))) {
                return $this->magicLambda($class, $magic === null ? null : $object, $name, $magic === null ? $static : null);
            }
        }
        if ($method === null) {
            $why = "class {$this->showClass($class->name)} does not have a method \"{$name}\"";
            return null;
        }
        $label = "{$this->showClass($class->name)}::{$method->name}()";
        $why = match (true) {
            $method->body === null && !$isFree && !($object !== null && $this->standIn !== null) => "cannot call abstract method {$label}",
            !$method->isStatic && $object === null => "non-static method {$label} cannot be called statically",
            !$canUse => "cannot access {$method->visibility} method {$label}",
            default => null,
        };
        return $why !== null ? null : new Lambda($method, [], $method->isStatic ? null : $object, $method->class, $object->class ?? $static->name ?? $class->name);
    }

    /** The class that a callable names, with the object that its methods get. */
    private function findCallableClass(string $name, ?Scope $s, ?ClassDef $scope, ?Obj &$object, ?ClassDef &$static, bool &$isExact, ?string &$why, bool $tells): ?ClassDef
    {
        $key = strtolower($name);
        if (!in_array($key, ['self', 'parent', 'static'], true)) {
            $class = $this->findClass($name);
            $why = "class \"{$name}\" not found";
            if ($class !== null && $object === null && $s?->object !== null && $s->class !== null && $this->classOf($s->object)->isA($s->class->name) && $s->class->isA($class->name)) {
                $object = $s->object;
            }
            $static = $class;
            $isExact = true;
            return $class;
        }
        if ($scope === null || ($key === 'static' && $s?->static === null)) {
            $why = "cannot access \"{$key}\" when no class scope is active";
            return null;
        }
        $class = $key === 'self' ? $scope : ($key === 'parent' ? $scope->parent : $s->static);
        if ($class === null) {
            $why = 'cannot access "parent" when current class scope has no parent';
            return null;
        }
        if ($tells && PHP_VERSION_ID >= 80200) {
            $this->deprecate("Use of \"{$key}\" in callables is deprecated");
        }
        $isExact = $key !== 'self';
        $object ??= $s?->object;
        $static = $s?->static?->isA($class->name) === true ? $s->static : $class;
        return $class;
    }

    private function nativeLambda(string $name): Lambda
    {
        $node = new Expr\Closure();
        return new Lambda(new FunctionDef($name, $node, [], null, [], $this->where()[0], false, false), [], null, null, null, $name);
    }

    /** A closure that goes through `__call`. */
    private function magicLambda(ClassDef $class, ?Obj $object, string $name, ?ClassDef $static = null): Lambda
    {
        $call = new Expr\Variable('__call');
        $node = new Expr\Closure(['params' => [new Node\Param(new Expr\Variable('args'), null, null, false, true)]]);
        $arguments = [new Node\Arg(new Expr\Variable('args'), false, true)];
        $target = $object === null
            ? new Expr\StaticCall(new Node\Name\FullyQualified($class->name), $name, $arguments)
            : new Expr\MethodCall($call, $name, $arguments);
        if (!$this->isCommandLine) {
            $function = new FunctionDef('{closure}', $node, $node->params, null, [new Stmt\Return_($target)], $this->where()[0], false, false);
            return new Lambda($function, ['__call' => $object], null, null, $class->name);
        }
        $function = new FunctionDef($name, $node, $node->params, null, [new Stmt\Return_($target)], $this->where()[0], false, false);
        return new Lambda($function, ['__call' => $object], $object, $class, $static->name ?? $class->name, null, null, $class);
    }

    /** @param array<int|string, mixed> $args */
    private function callMagic(ClassDef $class, ?Obj $object, string $name, array $args, ?string $static): mixed
    {
        if ($object instanceof GeneratorObj) {
            return $this->generatorMethod($object, $name, $args);
        }
        if ($object instanceof Lambda || $class->name === 'Closure') {
            return (new Closures($this))->call($object instanceof Lambda ? $object : null, $name, $args);
        }
        $this->calledAs = $name;
        $method = $class->getMethod($object === null ? '__callStatic' : '__call') ?? throw new \LogicException('It was found before');
        return $this->call($method, [$name, $args], $object, $static === null ? $class : $this->need($static));
    }

    /** @param array<int|string, mixed> $args */
    public function callValue(mixed $callable, array $args, bool $isLenient = true): mixed
    {
        $lambda = $this->toLambda($callable, $why) ?? throw $this->error('Error', "Value not callable: {$why}");
        $lambda === $callable || $lambda->dropNumber();
        return $this->callLambda($lambda, self::hand($args), $isLenient);
    }

    /** @param array<int|string, mixed> $args */
    public function callLambda(Lambda $lambda, array $args, bool $isLenient = false): mixed
    {
        if ($lambda->native !== null) {
            $this->wantsPlace = false;
            if (str_starts_with($lambda->native, 'enum ')) {
                [$class, $name] = explode('::', substr($lambda->native, 5));
                return $this->enumCall($this->need($class), $name, $args, false);
            }
            if ($this->isCommandLine && Natives::isBound($lambda->native)) {
                $this->natives->forbid($lambda->native, $args, !$isLenient && $this->current?->function->isStrict === true);
            }
            if ($isLenient && $this->natives->takesReferences($lambda->native)) {
                $this->checkGiven($args, null, $lambda->native);
            }
            $this->natives->isDynamic = true;
            return $this->callNative($lambda->native, $args, !$isLenient && $this->isCommandLine && $this->current?->function->isStrict === true);
        }
        if ($lambda->magic !== null) {
            return $this->callMagic($lambda->magic, $lambda->object, $lambda->function->name, $args, $lambda->static);
        }
        if ($isLenient && $lambda->function->takesReferences) {
            $this->checkGiven($args, $lambda->function, null, $lambda->invokes !== null ? 'Closure::__invoke' : null);
        }
        if ($lambda->invokes !== null) {
            return (new Closures($this))->call($lambda->invokes, '__invoke', $args);
        }
        $isMethod = $lambda->function->class !== null && !$lambda->function->node instanceof Expr;
        $static = $lambda->static === null ? null : $this->need($lambda->static);
        return $this->call($lambda->function, self::hand($args), $lambda->object, $static, $isMethod ? null : $lambda, $isLenient);
    }

    /**
     * Calls a method by name from outside the program or from a native function.
     *
     * @param array<int|string, mixed> $args
     */
    /** `__call`, unless the class of the framework has that method and its stand-in does not. */
    private function findMagicCall(ClassDef $class, string $name): ?FunctionDef
    {
        $magic = $class->getMethod('__call');
        if ($magic?->class?->isStub === true) {
            for ($parent = $class; $parent !== null; $parent = $parent->parent) {
                foreach (['LACKS', 'NOT_MODELLED'] as $list) {
                    if ($parent->isStub && isset($parent->constants[$list]) && in_array(strtolower($name), array_map(strtolower(...), (array) $this->classConstant($parent, $list)), true)) {
                        throw $this->lacking($parent, "{$parent->name}::{$name}()", '');
                    }
                }
            }
        }
        return $magic;
    }

    public function callMethod(Obj $object, string $name, array $args = []): mixed
    {
        if ($object instanceof GeneratorObj) {
            return $this->generatorMethod($object, $name, $args);
        }
        $class = $this->classOf($object);
        $method = $class->getMethod($name);
        if ($method === null) {
            $magic = $this->findMagicCall($class, $name) ?? throw $this->error('Error', "Call to undefined method {$class->name}::{$name}()");
            $this->calledAs = $name;
            return $this->call($magic, [$name, $args], $object, $class);
        }
        return $this->call($method, self::hand($args), $method->isStatic ? null : $object, $class, null, true);
    }

    private function methodCall(Expr\MethodCall|Expr\NullsafeMethodCall $e, Scope $s): mixed
    {
        $object = $this->link($e->var, $s);
        if ($this->isShort) {
            return null;
        }
        if ($object === null && $e instanceof Expr\NullsafeMethodCall) {
            $this->isShort = true;
            return null;
        }
        $wasShort = $this->isShort;
        $name = $e->name instanceof Node\Identifier ? $e->name->toString() : $this->eval($e->name, $s);
        if ($name instanceof Lambda) {
            return $this->callLambda($name, $this->args($e->args, $name->native !== null ? null : $name->function, $s, $name->native));
        }
        $this->isShort = $wasShort;
        if (!is_string($name)) {
            throw $this->error('Error', 'Method name must be a string');
        }
        if (!$object instanceof Obj) {
            throw $this->error('Error', "Call to a member function {$name}() on " . Types::nameOf($object));
        }
        $isCallable = $e->isFirstClassCallable();
        if ($object instanceof Lambda && $isCallable && strtolower($name) === '__invoke') {
            return $object;
        }
        if ($object instanceof Lambda && !$isCallable) {
            return $this->lambdaMethod($object, strtolower($name), $e, $s);
        }
        if ($object instanceof GeneratorObj && !$isCallable) {
            return $this->generatorMethod($object, $name, $this->args($e->args, null, $s));
        }
        $class = $this->classOf($object);
        $method = $this->findMethod($class, $name, $s);
        if ($method === null && $this->isCommandLine && $class->getMethod($name) === null && $this->findMagicCall($class, $name) === null && ($inner = $this->findInner($class, $object, $name)) !== null) {
            $object = $inner;
            $class = $this->classOf($object);
            $method = $class->getMethod($name); // even a private one
        }
        if ($method === null) {
            $magic = $this->findMagicCall($class, $name);
            if ($magic === null) {
                $hidden = $class->getMethod($name);
                throw $hidden !== null && !($hidden->visibility === 'public' && $hidden->class?->isStub === true)
                    ? $this->error('Error', "Call to {$hidden->visibility} method " . ($hidden->class->name ?? $class->name) . "::{$name}() from " . ($s->class === null ? 'global scope' : "scope {$s->class->name}"))
                    : $this->lacking($class, "{$class->name}::{$name}()", "Call to undefined method {$class->name}::{$name}()");
            }
            if ($isCallable) {
                return $this->magicLambda($class, $object, $name);
            }
            $args = $this->args($e->args, null, $s);
            $s->line = $e->getStartLine();
            $this->calledAs = $name;
            $this->checkUse($e);
            return $this->call($magic, [$name, $args], $object, $class);
        }
        if ($isCallable) {
            return new Lambda($method, [], $method->isStatic ? null : $object, $method->class, $class->name);
        }
        $args = $e->args === [] ? [] : $this->args($e->args, $method, $s);
        $s->line = $e->name->getStartLine();
        if (isset(Reflector::QUICK[$object->class]) && !$this->isCommandLine && ($answer = $this->natives->getReflector()->answerAtOnce($object, $method->name, $args)) !== null) {
            $this->returnsReference = false;
            return $answer[0];
        }
        $this->checkUse($e);
        $this->wantsPlace = $this->placeCall === $e;
        return $this->call($method, self::hand($args), $method->isStatic ? null : $object, $class);
    }

    /** Whether a call has only arguments by position, and how many. */
    private function isPlainCall(Expr\FuncCall $e, ?int $count): bool
    {
        return $e->args !== [] && ($count === null || count($e->args) === $count) && !self::any($e->args, static fn (Node $arg) => !$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null);
    }

    /** call_user_func() and call_user_func_array() where PHP makes no call for them, and calls the callable itself. */
    private function callUser(string $name, Expr\FuncCall $e, Scope $s): mixed
    {
        $values = $e->args;
        $callable = $this->eval(array_shift($values)->value, $s);
        $s->line = $e->getStartLine();
        try {
            $lambda = $this->toLambda($callable, $why);
        } catch (Thrown $thrown) {
            $class = is_string($callable) ? strstr($callable, '::', true) : (is_array($callable) ? $callable[0] ?? null : null);
            $isMissing = is_string($class) && !in_array(strtolower($class), ['', 'self', 'static', 'parent'], true) && $this->program->find($class) === null;
            if (PHP_VERSION_ID < 80400 && !$isMissing) {
                throw $thrown;
            }
            $error = $this->error('TypeError', "{$name}(): Argument #1 (\$callback) must be a valid callback, " . ($isMissing ? "class \"{$class}\" not found" : '(null)'));
            self::chain($error->object, $thrown->object);
            throw $error;
        }
        $lambda ??= $this->refuseMissing($callable) ?? throw $this->error('TypeError', "{$name}(): Argument #1 (\$callback) must be a valid callback, {$why}");
        if ($name === 'call_user_func') {
            $args = [];
            foreach ($values as $value) {
                $args[] = $this->eval($value->value, $s);
            }
        } else {
            $args = $this->eval($values[0]->value, $s);
            if (!is_array($args)) {
                throw $this->error('TypeError', 'call_user_func_array(): Argument #2 ($args) must be of type array, ' . Types::nameOf($args) . ' given');
            }
            $args = $this->natives->order($args);
        }
        $s->line = $e->getStartLine();
        if ($lambda->native === null) {
            $this->checkUse($e);
        }
        if ($lambda->native !== null ? $this->natives->takesReferences($lambda->native) : $lambda->function->takesReferences) {
            $this->checkGiven($args, $lambda->native !== null ? null : $lambda->function, $lambda->native, $lambda->invokes !== null ? 'Closure::__invoke' : null);
        }
        return $this->callLambda($lambda, self::hand($args));
    }

    /** Whether nothing uses what the next call returns. */
    private bool $discards = false;
    /** The name that the next call of __call() or __callStatic() stands for. */
    private ?string $calledAs = null;

    private function checkUse(Expr $e): void
    {
        $this->discards = $this->unused === $e;
        $this->unused = $this->discards ? null : $this->unused;
    }

    /** Says what PHP says when nothing uses what a function with #[\NoDiscard] returns. */
    private function tellUnused(FunctionDef $f, string $name): void
    {
        $attribute = $f->node instanceof Node\FunctionLike ? self::findAttribute($f->node->getAttrGroups(), 'nodiscard') : null;
        if ($attribute !== null && ($f->class?->isStub !== true || PHP_VERSION_ID >= 80500)) {
            $message = $this->makeAttribute($attribute, $f->class, $f->file, $f->isStrict)->props['message'];
            $this->warn("The return value of {$name} should either be used or intentionally ignored by casting it as (void)" . ($message === null || $message === '' ? '' : ", {$message}"), E_USER_WARNING);
        }
    }

    /** Whether an unknown member may well exist in the real framework class. */
    private function findStandIn(ClassDef $class, bool $withInterfaces = true): ?ClassDef
    {
        for ($at = $class; $at !== null; $at = $at->parent) {
            if ($at->isStub && ($withInterfaces || $this->program->isFrameworkName($at->name))) {
                return $at;
            }
        }
        foreach ([...$class->traits, ...($withInterfaces ? array_keys($class->ancestors) : [])] as $name) {
            $other = $this->program->find($name);
            if ($other?->isStub === true && $this->program->isFrameworkName($name)) {
                $first ??= $other;
                if ($this->program->getRealFile($other->name) !== null) {
                    return $other;
                }
            }
        }
        return $first ?? null;
    }

    /** The method a call reaches from here, or null when there is none it may see. */
    /** Whether this passes on a call that the application wrote. */
    private static function isMagic(Scope $s): bool
    {
        return in_array($s->function->name, ['__call', '__callStatic'], true);
    }

    /** Whether a method of a stub is its own, and not one of the class it stands for. */
    public function isInternal(FunctionDef $method): bool
    {
        if (str_ends_with($method->name, '_') && !str_starts_with($method->name, '__')) {
            return true;
        }
        for ($class = $method->class; $class !== null; $class = $class->parent) {
            if (in_array($method->name, isset($class->constants['INTERNAL']) ? (array) $this->classConstant($class, 'INTERNAL') : [], true)) {
                return true;
            }
        }
        return false;
    }

    private function findMethod(ClassDef $class, string $name, Scope $s, bool $isStatic = false): ?FunctionDef
    {
        $own = $isStatic ? null : $s->class?->getMethod($name);
        if ($own !== null && $own->visibility === 'private' && $own->class === $s->class && $class->isA($s->class->name)) {
            return $own;
        }
        $method = $class->getMethod($name);
        if ($method?->class?->isStub === true && (!$s->isStub || self::isMagic($s)) && $this->isInternal($method)) {
            return null;
        }
        return $method === null || $method->visibility === 'public' || $this->canSee($method->visibility, $method, $s->class) ? $method : null;
    }

    private function lambdaMethod(Lambda $lambda, string $name, Expr\MethodCall|Expr\NullsafeMethodCall $e, Scope $s): mixed
    {
        $isOwn = $name === '__invoke';
        $args = $this->args($e->args, !$isOwn || $lambda->native !== null ? null : $lambda->function, $s, $isOwn ? $lambda->native : null);
        $s->line = $e->name->getStartLine();
        $this->wantsPlace = $isOwn && $this->placeCall === $e;
        return (new Closures($this))->call($lambda, $e->name instanceof Node\Identifier ? $e->name->toString() : $name, $args);
    }

    /** The same closure with another `$this` and another scope. */
    public function copyLambda(Lambda $lambda, ?Obj $object, ?ClassDef $class): Lambda
    {
        $copy = clone $lambda;
        $copy->renumber();
        $copy->object = $object;
        $copy->scope = $class;
        $copy->static = $object instanceof Obj ? $object->class : $class?->name;
        $kept = $this->staticVariables[$this->nameStatics($lambda->function, null, $lambda)] ?? null;
        if ($kept !== null && !$lambda->isMade()) {
            $this->staticVariables[$this->nameStatics($lambda->function, null, $copy)] = array_map(static fn (mixed $value) => $value, $kept);
        }
        return $copy;
    }

    /** What PHP adds to warnings about what its next major version refuses. */
    public function failsLater(): string
    {
        return PHP_VERSION_ID < 80500 ? '' : ', this will be an error in PHP 9';
    }

    /** `parent::$name::get()` and `parent::$name::set($value)` in a hook. */
    private function parentHook(Expr\StaticPropertyFetch $property, string $hook, Expr\StaticCall $e, Scope $s): mixed
    {
        $name = $property->name instanceof Node\VarLikeIdentifier ? $property->name->toString() : '';
        $parent = $s->class?->parent ?? throw $this->error('Error', 'Cannot use "parent" when current class scope has no parent');
        $def = $parent->properties[$name] ?? throw $this->error('Error', "Undefined property {$parent->name}::\${$name}");
        $object = $s->object ?? throw new \LogicException('A hook has an object');
        if (!$this->canSee($def->visibility, $def, $s->class)) {
            throw $this->error('Error', "Cannot access {$def->visibility} property {$parent->name}::\${$name}");
        }
        $method = $def->hooks[$hook] ?? null;
        $args = $this->args($e->args, $method, $s);
        if ($method !== null) {
            return $this->call($method, self::hand($args), $object, $this->classOf($object));
        }
        $wanted = $hook === 'get' ? 0 : 1;
        if ($hook === 'set' && array_key_exists('value', $args)) {
            $args = [$args['value']];
        }
        foreach (array_keys($args) as $key) {
            if (is_string($key)) {
                throw $this->error('Error', "Unknown named parameter \${$key}");
            }
        }
        if (count($args) !== $wanted) {
            throw $this->error('ArgumentCountError', "{$parent->name}::\${$name}::{$hook}() expects exactly {$wanted} argument" . ($wanted === 1 ? '' : 's') . ', ' . count($args) . ' given');
        }
        if ($hook === 'set') {
            if ($def->type !== null) {
                [$fits, $args[0]] = $this->types->convert($def->type, $args[0], $s->function->isStrict, $def->class, $parent);
                if (!$fits) {
                    throw $this->error('TypeError', 'Cannot assign ' . Types::nameOf($args[0]) . " to property {$def->class->name}::\${$name} of type " . Types::writeOf($def));
                }
            }
            return $object->props[$name] = $args[0];
        }
        if (!array_key_exists($name, $object->props) && $def->type !== null) {
            throw $this->error('Error', 'Typed property ' . ($this->locate($this->classOf($object), $name, $s->class)[0] ?? $def)->class->name . "::\${$name} must not be accessed before initialization");
        }
        return $object->props[$name] ?? null;
    }

    private function staticCall(Expr\StaticCall $e, Scope $s): mixed
    {
        if ($e->class instanceof Expr\StaticPropertyFetch && $e->class->class instanceof Node\Name && $e->class->class->toLowerString() === 'parent' && $e->name instanceof Node\Identifier && in_array($e->name->toLowerString(), ['get', 'set'], true) && ($s->function->name[0] ?? '') === '$') {
            return $this->parentHook($e->class, $e->name->toLowerString(), $e, $s);
        }
        [$class, $name] = $this->resolveMember($e->class, $e->name, $s);
        if (!is_string($name)) {
            throw $this->error('Error', 'Method name must be a string');
        }
        if ($class->name === 'Closure') {
            if ($e->isFirstClassCallable()) {
                return Closures::hasMethod($name, true) ? $this->magicLambda($class, null, $name) : throw $this->error('Error', "Call to undefined method Closure::{$name}()");
            }
            $args = $this->args($e->args, null, $s);
            $s->line = $e->name->getStartLine();
            return (new Closures($this))->call(null, $name, $args);
        }
        if ($class->hasEnumMethod($name)) {
            return $e->isFirstClassCallable() ? $this->nativeLambda("enum {$class->name}::" . strtolower($name)) : $this->enumCall($class, strtolower($name), $this->args($e->args, null, $s), $s->function->isStrict);
        }
        $method = $this->findMethod($class, $name, $s, true);
        $isForwarding = $e->class instanceof Node\Name && in_array($e->class->toLowerString(), ['self', 'parent', 'static'], true);
        if ($class->node instanceof Stmt\Trait_ && ($method === null ? $class->getMethod('__callStatic') !== null : $method->isStatic) && $e->class instanceof Node\Name && !$isForwarding) {
            $called = $method->name ?? $name;
            $this->deprecate("Calling static trait method {$class->name}::{$called} is deprecated, it should only be called on a class using the trait");
        }
        $hasObject = $s->object !== null && !$e->hasAttribute('isDynamic') && $this->classOf($s->object)->isA($class->name);
        if ($method === null) {
            $magic = $hasObject ? $this->findMagicCall($class->isStub ? $class : $this->classOf($s->object), $name) : null;
            $static = $class->getMethod('__callStatic');
            if (($magic === null && $static === null) || ($this->isCommandLine && strcasecmp($name, '__construct') === 0)) {
                if (strcasecmp($name, '__construct') === 0) {
                    $hidden = $class->getMethod('__construct');
                    throw $hidden !== null && $hidden->visibility !== 'public' ? $this->error('Error', "Cannot call {$hidden->visibility} {$class->name}::__construct()") : $this->lacking($class, "{$class->name}::__construct()", 'Cannot call constructor');
                }
                $hidden = $class->getMethod($name);
                if ($hidden === null && $e->hasAttribute('isDynamic') && $s->object !== null && $class->getMethod('__call') !== null && $this->classOf($s->object)->isA($class->name)) {
                    throw $this->error('Error', "Non-static method {$class->name}::{$name}() cannot be called statically");
                }
                throw $hidden !== null && !($hidden->visibility === 'public' && $hidden->class?->isStub === true)
                    ? $this->error('Error', "Call to {$hidden->visibility} method " . ($hidden->class->name ?? $class->name) . "::{$name}() from " . ($s->class === null ? 'global scope' : "scope {$s->class->name}"))
                    : $this->lacking($class, "{$class->name}::{$name}()", "Call to undefined method {$class->name}::{$name}()");
            }
            if ($e->isFirstClassCallable()) {
                return $this->magicLambda($class, null, $name);
            }
            $args = $this->args($e->args, null, $s);
            $s->line = $e->getStartLine();
            if ($magic === null && $static->body === null && $this->isCommandLine) {
                throw $this->error('Error', "Cannot call abstract method {$class->name}::{$name}()");
            }
            $this->calledAs = $name;
            $this->checkUse($e);
            return $magic !== null ? $this->call($magic, [$name, $args], $s->object, $s->static) : $this->call($static, [$name, $args], null, $isForwarding ? $s->static : $class);
        }
        if ($method->body === null && $method->isStatic) {
            throw $this->error('Error', "Cannot call abstract method {$method->class?->name}::{$method->name}()");
        }
        if (!$method->isStatic && !$hasObject) {
            throw $this->error('Error', "Non-static method {$method->class?->name}::{$name}() cannot be called statically");
        }
        $static = $method->isStatic ? ($isForwarding && $s->static !== null ? $s->static : $class) : $s->static;
        $object = $method->isStatic ? null : $s->object;
        if ($e->isFirstClassCallable()) {
            return new Lambda($method, [], $object, $method->class, $static?->name);
        }
        $args = $this->args($e->args, $method, $s);
        $s->line = $e->name->getStartLine();
        $this->checkUse($e);
        $this->wantsPlace = $this->placeCall === $e;
        return $this->call($method, self::hand($args), $object, $static);
    }

    /** @param array<int|string, mixed> $args */
    public function enumCall(ClassDef $class, string $name, array $args, bool $isStrict): mixed
    {
        if ($name === 'cases') {
            return array_map(fn (string $case) => $this->case($class, $case), array_map(strval(...), array_keys($class->cases)));
        }
        $wanted = $args[0] ?? $args['value'] ?? throw $this->error('ArgumentCountError', "{$class->name}::{$name}() expects exactly 1 argument, 0 given");
        $type = $class->node instanceof Stmt\Enum_ ? $class->node->scalarType : null;
        if ($type !== null) {
            [$fits, $converted] = $this->types->convert($type, $wanted, $isStrict, null, null);
            $wanted = $fits ? $converted : throw $this->error('TypeError', "{$class->name}::" . ($name === 'tryfrom' ? 'tryFrom' : $name) . "(): Argument #1 (\$value) must be of type {$type->toString()}, " . Types::nameOf($wanted) . ' given');
        }
        if ($this->isCommandLine && !isset($this->checkedEnums[$class->name])) {
            $this->checkEnum($class);
        }
        foreach (array_keys($class->cases) as $case) {
            if ($this->case($class, $case)->props['value'] === $wanted) {
                return $this->case($class, $case);
            }
        }
        if ($name === 'tryfrom') {
            return null;
        }
        throw $this->error('ValueError', (is_string($wanted) ? '"' . $wanted . '"' : $wanted) . " is not a valid backing value for enum {$class->name}");
    }

    /**
     * The arguments for a class without a constructor.
     *
     * @param array<int|string, mixed> $args
     * @return array<int, mixed>
     */
    private function rejectNames(array $args): array
    {
        foreach (array_keys($args) as $key) {
            if (is_string($key)) {
                throw $this->error('Error', "Unknown named parameter \${$key}");
            }
        }
        return $args;
    }

    /** The line that PHP gives a call that is written on several: that of what comes after the name. */
    private function findCallLine(Expr\FuncCall $e, Scope $s): int
    {
        if ($e->getStartLine() === $e->getEndLine() || $e->name->getEndFilePos() < 0 || !is_file($s->function->file)) {
            return $e->getStartLine();
        }
        $line = $e->getAttribute('callLine');
        if ($line === null) {
            $rest = substr((string) file_get_contents($s->function->file), $e->name->getEndFilePos() + 1, 2000);
            preg_match('~^(?:\s+|//[^\n]*|\#(?!\[)[^\n]*|/\*.*?\*/|\))*~s', $rest, $skipped);
            $line = $e->name->getEndLine() + substr_count($skipped[0] ?? '', "\n");
            $e->setAttribute('callLine', $line);
        }
        return $line;
    }

    private function functionCall(Expr\FuncCall $e, Scope $s): mixed
    {
        $plain = $e->getAttribute('plain');
        if ($plain !== null && ($plain[2] === null || $this->program->findFunction($plain[2]) === null)) {
            $args = [];
            foreach ($e->args as $arg) {
                $args[] = $this->eval($arg->value, $s);
            }
            $s->line = $e->getStartLine();
            if ($this->dying === [] && Simple::suits($plain[1], $args)) {
                return $plain[0](...$args);
            }
            return $this->callNative($plain[0], $args, $s->function->isStrict);
        }
        if (!$e->name instanceof Node\Name) {
            $callee = $this->eval($e->name, $s);
            if (is_array($callee) || (is_string($callee) && str_contains($callee, '::'))) {
                return $this->callMember($callee, $e, $s);
            }
            $lambda = $this->toLambda($callee);
            if ($lambda === null) {
                $this->refuseMissing($callee);
                throw $callee instanceof Obj ? $this->error('Error', 'Object of type ' . $callee->class . ' is not callable') : $this->error('Error', is_string($callee) ? 'Call to undefined function ' . ($e->name instanceof Scalar\String_ ? preg_replace('/^\\\\/', '', $callee) : $callee) . '()' : 'Value of type ' . Types::nameOf($callee) . ' is not callable');
            }
            if ($e->isFirstClassCallable()) {
                return $lambda;
            }
            $args = $this->args($e->args, $lambda->native !== null ? null : $lambda->function, $s, $lambda->native);
            $s->line = $this->isCommandLine ? $this->findCallLine($e, $s) : $e->getStartLine();
            if ($lambda->native === null) {
                $this->checkUse($e);
            }
            $this->wantsPlace = $this->placeCall === $e;
            return $this->callLambda($lambda, self::hand($args));
        }
        $name = $e->name->toString();
        if ($name === 'die' && $this->isCommandLine) {
            $name = 'exit'; // PHP reads the one as the other
        }
        $namespaced = $e->name->getAttribute('namespacedName');
        $function = ($namespaced instanceof Node\Name ? $this->program->findFunction($namespaced->toString()) : null);
        $function ??= $this->natives->has($name) ? null : $this->program->findFunction($name);
        if ($function !== null) {
            if ($e->isFirstClassCallable()) {
                return new Lambda($function);
            }
            $args = $this->args($e->args, $function, $s);
            $s->line = $e->getStartLine();
            $this->checkUse($e);
            $this->wantsPlace = $this->placeCall === $e;
            return $this->call($function, self::hand($args));
        }
        if (!$this->natives->has($name)) {
            if (($this->isMissing($name) && !Natives::isOff($name)) || (!$s->isStub && isset($this->natives->disabled[strtolower($name)]))) {
                throw $this->error('Error', 'Call to undefined function ' . ($namespaced instanceof Node\Name ? $namespaced->toString() : $name) . '()');
            }
            throw $this->unsupported("The function {$name}() is not modelled" . ($this->natives->isKnown($name) ? ' here: this PHP does not have the extension it comes with' : (HostNames::hasFunction($name) ? '' : ', and was not found in the project')));
        }
        if ($e->isFirstClassCallable()) {
            return $this->nativeLambda($name);
        }
        if ($this->isCommandLine && strtolower($name) === 'assert' && (int) $this->settings()->get('zend.assertions') <= 0) {
            return true;
        }
        $plain = Simple::find(strtolower($name));
        if ($plain !== null && count($e->args) >= $plain[0] && count($e->args) <= strlen($plain[1]) && $this->isPlainCall($e, null)) {
            $isElsewhere = $namespaced instanceof Node\Name && str_contains($namespaced->toString(), '\\');
            $e->setAttribute('plain', [strtolower($name), $plain[1], $isElsewhere ? $namespaced->toString() : null]);
        }
        $isCompiled = ($this->isCommandLine || $this->hosts !== null) && ($e->name instanceof Node\Name\FullyQualified || $namespaced === null || !str_contains($namespaced->toString(), '\\'));
        // In a scenario it matters for a Number only, which asks for the types that the caller asks for.
        if ($isCompiled && in_array(strtolower($name), ['call_user_func', 'call_user_func_array'], true) && $this->isPlainCall($e, strtolower($name) === 'call_user_func' ? null : 2)) {
            return $this->callUser(strtolower($name), $e, $s);
        }
        if ($isCompiled && $this->isCommandLine && strtolower($name) === 'sprintf' && $this->isPlainCall($e, null) && ($parts = Formats::split($e->args[0]->value, count($e->args) - 1)) !== null) {
            $values = array_map(fn (Node\Arg $arg) => $this->eval($arg->value, $s), array_slice($e->args, 1));
            $s->line = $e->getStartLine();
            return Formats::join($this, $parts, $values);
        }
        $args = $this->args($e->args, null, $s, $name);
        if ($this->isCommandLine && strtolower($name) === 'assert' && array_keys($args) === ['description'] && count($e->args) === 1 && !$e->args[0]->unpack) {
            throw $this->error('Error', 'Named parameter $description overwrites previous argument');
        }
        if ($this->isCommandLine && count($args) === 1 && count($e->args) === 1 && $e->args[0] instanceof Node\Arg && strtolower($name) === 'assert') {
            $args[is_string(array_key_first($args)) ? 'description' : 1] = AssertText::write($e->args[0], $this->program->getText($s->function->file)) ?? ($args[array_key_first($args)] ? '' : throw $this->unsupported('The message of this assertion is not modelled'));
        }
        $s->line = $e->getStartLine();
        if (count($args) === 2 && ShortCalls::isShort($name, $e)) {
            $order = $this->order($args[0], $args[1]);
            return (strtolower($name) === 'min' ? $order < 0 : $order >= 0) ? $args[0] : $args[1];
        }
        return $this->callNative($name, $args, $s->function->isStrict);
    }

    /**
     * Calls a function of PHP, and sees to it that what it writes suits the properties that hold the references.
     *
     * @param array<int|string, mixed> $args
     */
    private function callNative(string $name, array $args, bool $isStrict): mixed
    {
        if (($this->held->holders ?? []) === [] || !$this->natives->takesReferences($name)) {
            return $this->natives->call($name, $args, $isStrict);
        }
        $before = [];
        foreach ($args as $key => $value) {
            if ($this->held->find($args, $key) !== []) {
                $before[$key] = $value;
            }
        }
        $result = $this->natives->call($name, $args, $isStrict);
        foreach ($before as $key => $value) {
            if ($args[$key] !== $value) {
                [$written, $args[$key]] = [$args[$key], $value];
                $args[$key] = $this->held->convert($args, $key, $written, $isStrict);
            }
        }
        return $result;
    }

    /**
     * `$f()` where that is "A::b" or an array.
     *
     * @param string|array<mixed> $callee
     */
    private function callMember(string|array $callee, Expr\FuncCall $e, Scope $s): mixed
    {
        if (is_array($callee) && (count($callee) !== 2 || !array_key_exists(0, $callee) || !array_key_exists(1, $callee))) {
            throw $this->error('Error', count($callee) !== 2 ? 'Array callback must have exactly two elements' : 'Array callback has to contain indices 0 and 1');
        }
        [$target, $name] = is_array($callee) ? $callee : [substr($callee, 0, (int) strrpos($callee, '::')), substr($callee, (int) strrpos($callee, '::') + 2)];
        if (!is_string($target) && !$target instanceof Obj) {
            throw $this->error('Error', 'First array member is not a valid class name or object');
        }
        if (!is_string($name)) {
            throw $this->error('Error', 'Second array member is not a valid method');
        }
        $member = $name === '' ? new Literal($name, $e->getAttributes()) : new Node\Identifier($name, $e->getAttributes());
        $call = $target instanceof Obj
            ? new Expr\MethodCall(new Literal($target, $e->getAttributes()), $member, $e->args, $e->getAttributes())
            : new Expr\StaticCall(new Node\Name\FullyQualified($this->need($target)->name), $member, $e->args, ['isDynamic' => true] + $e->getAttributes());
        if ($this->placeCall === $e) {
            $this->placeCall = $call;
        }
        if ($this->unused === $e) {
            $this->unused = $call;
        }
        return $call instanceof Expr\MethodCall ? $this->methodCall($call, $s) : $this->staticCall($call, $s);
    }

    // Statements

    /** @param array<Stmt> $statements */
    private function block(array $statements, Scope $s): int
    {
        $statements = array_values($statements);
        $at = 0;
        if ($this->enters) {
            $at = self::findLabel($statements, $s) ?? 0;
            $this->enters = !$statements[$at] instanceof Stmt\Label;
        }
        for ($count = count($statements); $at < $count; $at++) {
            $statement = $statements[$at];
            // Of a condition before its first statement, or of what threw before a catch.
            if ($this->dying !== []) {
                $this->destroyDue();
            }
            $signal = $this->run($statement, $s);
            if ($this->typedReferences !== []) {
                $this->checkReferences();
            }
            if ($this->dying !== [] && ($this->destroysAtOnce || !$s->isStub)) {
                $this->destroy();
            }
            if ($this->isSilent) {
                $this->headers()->look();
            }
            if ($signal === self::GOTO && ($label = self::findLabel($statements, $s)) !== null) {
                $at = $label;
                $signal = self::NORMAL;
                if (!$statements[$at] instanceof Stmt\Label) {
                    $this->enters = true;
                    $at--;
                }
            }
            if ($signal !== self::NORMAL) {
                return $signal;
            }
        }
        return self::NORMAL;
    }

    /** @param list<Stmt> $statements */
    private static function findLabel(array $statements, Scope $s): ?int
    {
        foreach ($statements as $index => $statement) {
            if ($statement instanceof Stmt\Label && $statement->name->toString() === $s->goto) {
                return $index;
            }
        }
        foreach ($statements as $index => $statement) {
            if (self::findBranch($statement, $s) !== null) {
                return $index;
            }
        }
        return null;
    }

    /**
     * The statements in an if, a try or a block that have the label a goto looks for. PHP lets it go into no others.
     *
     * @return array<Stmt>|null
     */
    private static function findBranch(Stmt $statement, Scope $s): ?array
    {
        $branches = match (true) {
            $statement instanceof Stmt\If_ => [$statement->stmts, ...array_map(static fn (Stmt\ElseIf_ $elseif) => $elseif->stmts, $statement->elseifs), $statement->else->stmts ?? []],
            $statement instanceof Stmt\TryCatch => [$statement->stmts, ...array_map(static fn (Stmt\Catch_ $catch) => $catch->stmts, $statement->catches)],
            $statement instanceof Stmt\Block => [$statement->stmts],
            default => [],
        };
        foreach ($branches as $branch) {
            if (self::findLabel(array_values($branch), $s) !== null) {
                return $branch;
            }
        }
        return null;
    }

    /** What a goto looks for and is not around it is in a block, such as that of an if. */
    private function refuseGoto(int $signal, Scope $s): void
    {
        if ($signal === self::GOTO) {
            throw $this->unsupported("goto {$s->goto} goes into a block: this is not supported");
        }
    }

    /** Tells that a property is a reference to something that may be written elsewhere. */
    public function watchReference(Obj $object, string $name): void
    {
        $def = $this->classOf($object)->slots[$name] ?? null;
        if ($def?->type !== null) {
            $this->held === null ? $this->typedReferences[] = [\WeakReference::create($object), $def, $name] : $this->held->add($object, $def, $name);
        }
    }

    /**
     * What a value becomes where it is written to a variable that a typed property may refer to.
     *
     * @param array<int|string, mixed> $places
     */
    public function fitReference(array $places, int|string $key, mixed $value): mixed
    {
        return $this->held === null || $this->held->holders === [] ? $value : $this->held->convert($places, $key, $value, $this->current?->function->isStrict === true);
    }

    /** PHP refuses to write what a property cannot hold through a reference to it too. */
    private function checkReferences(): void
    {
        // One that nothing else refers to any more does no harm for a while: it is the asking that takes time.
        $isRound = (++$this->rounds & 31) === 0;
        foreach ($this->typedReferences as $index => $watched) {
            [$object, $def, $key] = $watched;
            $object = $object->get();
            if ($object === null || !array_key_exists($key, $object->props)) {
                unset($this->typedReferences[$index]);
                continue;
            }
            $value = $object->props[$key];
            // Whether a property can hold a value depends on no more than this.
            $kind = is_bool($value) ? ($value ? 'true' : 'false') : ($value instanceof Obj ? $value->class : gettype($value));
            if (($watched[3] ?? null) !== $kind) {
                if ($def->type !== null) {
                    [$fits, $converted] = $this->types->convert($def->type, $value, true, $def->class, $this->classOf($object));
                    if (!$fits || $converted !== $value) {
                        throw $this->unsupported("Writing a value that \${$def->name} cannot hold through a reference to it is not supported");
                    }
                }
                $this->typedReferences[$index][3] = $kind;
            }
            unset($value);
            if ($isRound && \ReflectionReference::fromArrayElement($object->props, $key) === null) {
                unset($this->typedReferences[$index]);
            }
        }
    }

    /** Runs the destructors of what is gone, before anything else happens. */
    public function destroyDue(): void
    {
        if ($this->dying !== [] && $this->destroysAtOnce) {
            $this->destroy();
        }
    }

    /** Runs the destructors that are due, or those of all objects when the process ends. */
    public function destroy(bool $isEnd = false, ?Thrown $pending = null): void
    {
        $thrown = $pending;
        while ($this->dying !== []) {
            // A destructor that runs destroys what dies meanwhile, and not those that wait after it.
            [$due, $this->dying] = [$this->dying, []];
            try {
                while (($object = array_shift($due)) !== null) {
                    $thrown = $this->end($object, $thrown);
                }
            } finally {
                $this->dying = [...$due, ...$this->dying];
            }
        }
        do {
            $found = false;
            foreach ($isEnd ? $this->getMortals() : [] as $object) {
                if ($object instanceof GeneratorRun ? !$object->isDone && $object->fiber !== null : !$object->isDestroyed) {
                    $found = $this->isCommandLine; // its destructor may make others
                    if ($object instanceof MortalObj) {
                        $object->isDestroyed = true;
                    }
                    $thrown = $this->end($object, $thrown);
                }
            }
        } while ($found);
        if ($thrown !== null && $thrown !== $pending) {
            throw $thrown;
        }
    }

    public function hasDying(): bool
    {
        return $this->dying !== [];
    }

    /** @return list<MortalObj|GeneratorRun> */
    public function takeAllDying(): array
    {
        [$due, $this->dying] = [$this->dying, []];
        return $due;
    }

    /** Runs the destructor of one object, and says which exception goes on: PHP runs it although there is one. */
    public function end(MortalObj|GeneratorRun $object, ?Thrown $pending): ?Thrown
    {
        try {
            if ($object instanceof GeneratorRun) {
                $this->closeGenerator($object);
            } elseif ($object instanceof FiberObj) {
                $this->fibers->close($object);
            } elseif ($object->lazy === null && $object->instance === null) {
                $hook = $this->isCommandLine ? $this->classOf($object)->getMethod('__destruct') : null;
                if ($hook !== null && $hook->visibility !== 'public' && !$this->canSee($hook->visibility, $hook, $this->current?->class)) {
                    $message = "Call to {$hook->visibility} {$object->class}::__destruct() from " . ($this->current?->class === null ? 'global scope' : "scope {$this->current->class->name}");
                    if ($this->current === null) {
                        [$home, $this->home] = [$this->home, ['Unknown', 0]];
                        $this->warn("{$message} during shutdown ignored");
                        $this->home = $home;
                        return $pending;
                    }
                    throw $this->error('Error', $message);
                }
                $this->callMethod($object, '__destruct');
            }
        } catch (Thrown $thrown) {
            self::chain($thrown->object, $pending?->object);
            return $thrown;
        }
        return $pending;
    }

    /** Has an exception know of the one that was on its way when it was thrown. */
    public static function chain(Obj $new, ?Obj $old): void
    {
        for ($one = $old; $one !== null; $one = $one->props['previous'] ?? null) {
            if ($one === $new) {
                return;
            }
        }
        for ($one = $new; $old !== null && $one !== $old; $one = $one->props['previous']) {
            if (($one->props['previous'] ?? null) === null) {
                $one->props['previous'] = $old;
                return;
            }
        }
    }

    /** @return list<MortalObj|GeneratorRun> in the order they were made */
    private function getMortals(): array
    {
        $all = [];
        foreach ($this->mortals as $object => $isKnown) {
            $all[] = $object;
        }
        return $all;
    }

    /**
     * Runs the statements of a method or of a file of the project one by one, for
     * code that sets up an application: what is not modelled is left out and told.
     *
     * @param list<mixed> $args
     * @param string|null $only a pattern that the text of a statement must match, or it is skipped
     * @return list<string> why each statement that was left out could not run
     */
    public function runEach(Obj|string $target, string $method, array $args, ?string $only): array
    {
        $function = null;
        if ($target instanceof Obj) {
            $class = $this->classOf($target);
            $function = $class->getMethod($method);
            if ($function === null || $function->class?->isStub !== false) {
                return [];
            }
            $statements = $function->body ?? [];
            $s = new Scope($function, $this->current, $target, $function->class, $class);
        } else {
            $file = "{$this->program->getRoot()}/{$target}";
            if (!is_file($file)) {
                return [];
            }
            [$statements, $isStrict] = $this->program->getIncluded($file);
            $statements = array_merge(...array_map(static fn (Stmt $one) => $one instanceof Stmt\Namespace_ ? $one->stmts : [$one], $statements));
            $s = new Scope(new FunctionDef('', $statements[0] ?? new Stmt\Nop(), [], null, $statements, $file, $isStrict, false), $this->current);
        }
        $text = $only === null ? '' : (string) file_get_contents($s->function->file);
        $saved = $this->current;
        $problems = [];
        try {
            if ($function !== null) {
                $this->bind($function, $args, $s, true);
            }
            foreach ($statements as $statement) {
                if ($statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse || $statement instanceof Stmt\Declare_ || $statement instanceof Stmt\ClassLike || $statement instanceof Stmt\Function_
                    || ($only !== null && preg_match($only, substr($text, $statement->getStartFilePos(), $statement->getEndFilePos() - $statement->getStartFilePos() + 1)) !== 1)) {
                    continue;
                }
                $this->current = $s;
                try {
                    if ($this->run($statement, $s) !== self::NORMAL) {
                        break;
                    }
                } catch (PhpSourceError|Halt $error) {
                    $problems[] = $error->getMessage();
                } catch (Thrown $thrown) {
                    $problems[] = "{$s->function->file}:{$s->line}: {$thrown->object->class}: " . ($thrown->object->props['message'] ?? '');
                }
            }
        } finally {
            $this->current = $saved;
        }
        return $problems;
    }

    /** What Composer does: classes are found without it, but some packages have a file that runs. */
    private function loadPackages(string $file): mixed
    {
        if (!$this->isPage) {
            return true;
        }
        [$isUnused, $this->isValueUnused] = [$this->isValueUnused, false];
        $isFirst = !isset($this->included[$file]);
        $this->included[$file] = true;
        foreach ($isFirst ? $this->program->getAutoloadedFiles() : [] as $one) {
            // They have their own variables, and those of the program are the ones of its first file.
            $this->globals ??= $this->current;
            $this->includeFile($one, null, true);
        }
        $directory = dirname($file) . '/composer';
        if ($isUnused || !is_file("{$directory}/ClassLoader.php")) {
            return true;
        }
        $this->program->getIncluded("{$directory}/ClassLoader.php");
        $loader = $this->instantiate($this->need('Composer\Autoload\ClassLoader'), [dirname($file)]);
        foreach (['psr4' => 'setPsr4', 'namespaces' => 'set'] as $name => $method) {
            foreach (is_file("{$directory}/autoload_{$name}.php") ? $this->includeFile("{$directory}/autoload_{$name}.php") : [] as $prefix => $paths) {
                $this->callMethod($loader, $method, [$prefix, $paths]);
            }
        }
        $this->callMethod($loader, 'addClassMap', [$this->includeFile("{$directory}/autoload_classmap.php")]);
        return $loader;
    }

    /** Where PHP finds a file whose path is not absolute, apart from the directory of the file that asks for it. */
    public function findIncluded(string $file): ?string
    {
        if (str_starts_with($file, '/')) {
            return @is_file($file) ? $file : null;
        }
        $home = $this->directory ?? $this->program->getRoot();
        $own = $this->isCommandLine ? [dirname($this->where()[0])] : [];
        foreach (preg_match('~^\.\.?/~', $file) === 1 ? ['.'] : [...explode(PATH_SEPARATOR, $this->includePath), ...$own] as $directory) {
            $path = (str_starts_with($directory, '/') ? '' : "{$home}/") . "{$directory}/{$file}";
            if (@is_file($path)) {
                return (string) realpath($path);
            }
            if ($this->natives->findWritten($path) !== null) {
                return $path;
            }
        }
        return null;
    }

    /** @return list<string> */
    public function listIncluded(): array
    {
        return array_keys($this->included);
    }

    private function evalInclude(Expr\Include_ $e, Scope $s): mixed
    {
        $file = $this->toString($this->eval($e->expr, $s));
        if ($this->isCommandLine) {
            return $this->includeFromDisk($file, $e->type, $s);
        }
        $path = str_starts_with($file, '/') ? $file : dirname($s->function->file) . "/{$file}";
        if ($this->isPage) {
            $path = $this->findIncluded($file) ?? $path;
        }
        $written = $this->natives->findWritten($path);
        if ($written !== null) {
            $path = $this->program->addText($path, $written);
        } elseif (!is_file($path) && !str_ends_with($path, '/vendor/autoload.php')) {
            if ($e->type === Expr\Include_::TYPE_INCLUDE || $e->type === Expr\Include_::TYPE_INCLUDE_ONCE) {
                $this->warn("include({$file}): Failed to open stream: No such file or directory");
                $this->warn("include(): Failed opening '{$file}' for inclusion (include_path='{$this->includePath}')");
                return false;
            }
            throw $this->error('Error', "Failed opening required '{$file}'");
        }
        if ($written === null && !is_file($path)) {
            return true;
        }
        // The text of other files would end up in the output.
        if ($written === null && !str_ends_with(strtolower($path), '.php') && !str_starts_with((string) realpath($path), realpath($this->program->getRoot()) . '/')) {
            throw $this->unsupported("{$file} is no PHP file, and it is outside of the project");
        }
        return $this->includeFile($path, $s, $e->type === Expr\Include_::TYPE_INCLUDE_ONCE || $e->type === Expr\Include_::TYPE_REQUIRE_ONCE, [1 => 'include', 'include_once', 'require', 'require_once'][$e->type]);
    }

    private function includeFromDisk(string $file, int $type, Scope $s): mixed
    {
        $how = [1 => 'include', 'include_once', 'require', 'require_once'][$type];
        $isOnce = $type === Expr\Include_::TYPE_INCLUDE_ONCE || $type === Expr\Include_::TYPE_REQUIRE_ONCE;
        $this->running[] = [$this->current, $how, null];
        try {
            $found = $this->natives->disk()->findIncluded($file, dirname($s->function->file), $how);
            if ($found === null && str_starts_with($how, 'include')) {
                $this->warn("{$how}(): Failed opening '{$file}' for inclusion (include_path='{$this->includePath}')");
                return false;
            }
        } finally {
            array_pop($this->running);
        }
        if ($found === null) {
            throw $this->error('Error', "Failed opening required '{$file}' (include_path='{$this->includePath}')");
        }
        [$path, $text] = $found;
        if ($isOnce && isset($this->included[$path])) {
            return true;
        }
        if ($text !== null) {
            $this->included[$path] = true;
            try {
                $path = $this->program->addText($path, $text);
            } catch (PhpSourceError $error) {
                $this->compile($path . '#' . substr(md5($text), 0, 8), true); // PHP says itself what is wrong with it
                throw $error;
            }
        }
        return $this->includeFile($path, $s, $isOnce, $how);
    }

    private function run(Stmt $n, Scope $s): int
    {
        $s->line = $n->getStartLine();
        switch ($n::class) {
            case Stmt\Expression::class:
                if ($n->expr instanceof Expr\Variable && is_string($n->expr->name) && $n->expr->name !== 'this') {
                    return self::NORMAL; // PHP does not even read it
                }
                $this->isValueUnused = $n->expr instanceof Expr\Include_;
                if ($n->expr instanceof Expr\Assign && $n->expr->var instanceof Expr\Variable && is_string($n->expr->var->name)) {
                    $this->assign($n->expr->var, $this->eval($n->expr->expr, $s), $s);
                    return self::NORMAL;
                }
                if ($n->expr instanceof Expr\Assign && !self::bindsParts($n->expr->var)) {
                    $target = $this->aim($n->expr->var, $n->expr->expr, $s, $this->isCommandLine ? 'write' : null);
                    $this->assign($target, $this->eval($n->expr->expr, $s), $s);
                    return self::NORMAL;
                }
                if ($this->isCommandLine && $n->expr instanceof Expr\FuncCall && $n->expr->name instanceof Node\Name && in_array($called = $n->expr->name->toLowerString(), ['gc_collect_cycles', 'array_splice'], true)) {
                    $called === 'array_splice' ? $this->natives->isPartUnused = true : $this->collector->isCountUnused = true;
                }
                if (PHP_VERSION_ID >= 80500 && self::isCall($n->expr)) {
                    $this->unused = $n->expr;
                }
                $this->eval($n->expr, $s);
                return self::NORMAL;
            case Stmt\Return_::class:
                if (($s->wantsPlace || $s->function->byRef) && $n->expr !== null && $s->generator === null && (self::isPlace($n->expr) ? $s->wantsPlace || $this->isCommandLine : self::isCall($n->expr))) {
                    if (self::isPlace($n->expr)) {
                        $place = &$this->ref($n->expr, $s, true);
                    } else {
                        $place = &$this->refCall($n->expr, $s, $s->function->byRef ? 'Only variable references should be returned by reference' : null);
                    }
                    $s->place = [&$place];
                    $s->return = $place;
                } else {
                    if ($s->function->byRef && $n->expr !== null && $s->generator === null && !self::isPlace($n->expr)) {
                        $s->return = $fresh = $this->eval($n->expr, $s);
                        $s->tellsReturn = true;
                        if ($s->wantsPlace && $this->isCommandLine) {
                            $s->place = [&$fresh];
                        }
                        return self::RETURN;
                    }
                    $s->return = $n->expr === null ? null : $this->eval($n->expr, $s);
                    if ($n->expr === null && $s->function->byRef && $s->generator === null && $this->isCommandLine) {
                        self::returnNothing($s);
                    }
                }
                $this->returnLine = $n->getStartLine();
                if ($s->tries > 0 && $s->generator === null && $s->place === null && $s->function->returnType !== null && $this->isCommandLine) {
                    $this->checkReturn($s->function, $s, self::RETURN);
                    $s->isChecked = true;
                } else {
                    $s->isChecked = false;
                }
                return self::RETURN;
            case Stmt\If_::class:
                if ($this->enters) {
                    return $this->block(self::findBranch($n, $s) ?? [], $s);
                }
                if ($this->isTrue($n->cond, $s)) {
                    return $this->block($n->stmts, $s);
                }
                foreach ($n->elseifs as $elseif) {
                    $s->line = $elseif->getStartLine();
                    if ($this->isTrue($elseif->cond, $s)) {
                        return $this->block($elseif->stmts, $s);
                    }
                }
                return $n->else === null ? self::NORMAL : $this->block($n->else->stmts, $s);
            case Stmt\Foreach_::class:
                return $this->foreach($n, $s);
            case Stmt\While_::class:
                while ($this->isTrue($n->cond, $s)) {
                    if ($this->leaves($signal = $this->block($n->stmts, $s))) {
                        return $this->leave($signal);
                    }
                    $s->line = $n->getStartLine();
                }
                return self::NORMAL;
            case Stmt\Do_::class:
                do {
                    if ($this->leaves($signal = $this->block($n->stmts, $s))) {
                        return $this->leave($signal);
                    }
                } while ($this->isTrue($n->cond, $s));
                return self::NORMAL;
            case Stmt\For_::class:
                $this->evalAll($n->init, $s);
                while ($n->cond === [] || (isset($n->cond[1]) ? $this->isTruthy($this->evalAll($n->cond, $s, true)) : $this->isTrue($n->cond[0], $s))) {
                    if ($this->leaves($signal = $this->block($n->stmts, $s))) {
                        return $this->leave($signal);
                    }
                    $this->evalAll($n->loop, $s);
                }
                return self::NORMAL;
            case Stmt\Switch_::class:
                return $this->switch($n, $s);
            case Stmt\Break_::class:
            case Stmt\Continue_::class:
                $this->levels = $n->num instanceof Scalar\Int_ ? $n->num->value : 1;
                return $n instanceof Stmt\Break_ ? self::BREAK : self::CONTINUE;
            case Stmt\TryCatch::class:
                return $this->try($n, $s);
            case Stmt\Echo_::class:
                foreach ($n->exprs as $expr) {
                    $text = $this->toString($this->eval($expr, $s));
                    $this->destroyDue();
                    $this->output .= $text;
                    $this->bufferer->hasSizes && $this->bufferer->overflow();
                }
                return self::NORMAL;
            case Stmt\Unset_::class:
                foreach ($n->vars as $var) {
                    $this->unset($var, $s);
                }
                return self::NORMAL;
            case Stmt\Static_::class:
                foreach ($n->vars as $var) {
                    $key = $s->include !== null && $this->isCommandLine ? $s->statics ??= 'file' . ++$this->lambdaCount : $this->nameStatics($s->function, $s->class, $s->lambda);
                    $name = is_string($var->var->name) ? $var->var->name : throw $this->unsupported('This static variable is not supported');
                    $this->staticVariables[$key] ??= [];
                    if (!array_key_exists($name, $this->staticVariables[$key])) {
                        $value = $var->default === null ? null : $this->eval($var->default, $s);
                        if (array_key_exists($name, $this->staticVariables[$key])) {
                            // The function called itself, and that call was faster.
                            $s->vars[$name] = &$this->staticVariables[$key][$name];
                            continue;
                        }
                        $this->staticVariables[$key][$name] = $value;
                        if ($var->default === null || $var->default instanceof Scalar || $var->default instanceof Expr\ConstFetch || $var->default instanceof Expr\Array_) {
                            $this->firstValues['variables'][$key][$name] = $value;
                        }
                    }
                    $s->vars[$name] = &$this->staticVariables[$key][$name];
                }
                return self::NORMAL;
            case Stmt\Block::class:
                return $this->block($n->stmts, $s);
            case Stmt\InlineHTML::class:
                $isFirst = $this->isCommandLine && $n->getStartFilePos() === 0 && str_starts_with($n->value, '#!');
                $this->output .= $isFirst ? preg_replace('/^.*(\n|$)/', '', $n->value) : $n->value;
                $this->bufferer->hasSizes && $this->bufferer->overflow();
                return self::NORMAL;
            case Stmt\Global_::class:
                $globals = $this->globals ?? throw $this->unsupported('`global` is not supported');
                foreach ($n->vars as $var) {
                    $name = $var instanceof Expr\Variable ? $this->variableName($var, $s) : throw $this->unsupported('This `global` is not supported');
                    if ($globals !== $s) {
                        $this->shared[$name] = true;
                        $s->vars[$name] = &$globals->vars[$name];
                    }
                }
                return self::NORMAL;
            case Stmt\Const_::class:
                foreach ($this->isCommandLine ? $n->consts : [] as $constant) {
                    $name = $constant->namespacedName?->toString() ?? $constant->name->toString();
                    $s->isInitial = true;
                    try {
                        $value = $this->eval($constant->value, $s);
                    } finally {
                        $s->isInitial = false;
                    }
                    if ($name === '__COMPILER_HALT_OFFSET__' || $this->findDefined($name) !== null || HostNames::hasConstant($name)) {
                        $this->warn('Constant ' . self::showConstant($name) . ' already defined' . $this->failsLater());
                    } else {
                        $this->defined[$name] = $value;
                        $this->declared[$name] = [$n, $s->function->file, $s->function->isStrict];
                    }
                }
                return self::NORMAL;
            case Stmt\Interface_::class:
            case Stmt\Trait_::class:
            case Stmt\Enum_::class:
            case Stmt\Class_::class:
                $this->linker?->declare($n->namespacedName?->toString() ?? '', $n, $s->function->file);
                return self::NORMAL;
            case Stmt\Declare_::class:
                return $n->stmts === null ? self::NORMAL : $this->block($n->stmts, $s);
            case Stmt\Nop::class:
            case Stmt\Label::class:
                return self::NORMAL;
            case Tick::class:
                $this->tick($n->every);
                return self::NORMAL;
            case Stmt\Function_::class:
                $this->linker === null || $this->declareFunctions([$n], $s->function->file);
                $this->reached[strtolower($n->namespacedName?->toString() ?? $n->name->toString())] = true;
                return self::NORMAL;
            case Stmt\Goto_::class:
                $s->goto = $n->name->toString();
                return self::GOTO;
        }
        throw $this->unsupported('`' . str_replace(['PhpParser\\Node\\Stmt\\', '_'], '', $n::class) . '` statements are not supported');
    }

    /** What PHP says when a class uses a trait with #[\Deprecated]. */
    public function tellTraitUse(ClassDef $trait, string $name): void
    {
        if (PHP_VERSION_ID >= 80500) {
            $this->tellDeprecated($trait->node->attrGroups, "Trait {$trait->name} used by {$name}", null);
        }
    }

    /** @var list<string> the functions of a program on the command line, as they were declared */
    public array $functions = [];

    /** @param array<Stmt> $statements */
    private function declareFunctions(array $statements, string $file): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                $this->declareFunctions($statement->stmts, $file);
            } elseif ($statement instanceof Stmt\Function_) {
                $name = $statement->namespacedName?->toString() ?? $statement->name->toString();
                $old = $this->program->declareFunction($statement, $file);
                if ($old !== null || (function_exists($name) && (new \ReflectionFunction($name))->isInternal())) {
                    $this->fail('Cannot redeclare ' . (PHP_VERSION_ID < 80400 ? '' : 'function ') . "{$name}()" . ($old === null ? '' : " (previously declared in " . self::showFile($old->file) . ":{$old->getLine()})"), $file, $statement->name->getStartLine());
                }
                $this->functions[] = strtolower($name);
            }
        }
    }

    /** Where the static variables of a function are kept. A closure made of a function shares those of the function. */
    /** @return array<string, mixed> the static variables of a function, as getStaticVariables() gives them */
    public function readStatics(FunctionDef $f, ?ClassDef $class, ?Lambda $lambda): array
    {
        $values = [];
        $kept = $this->staticVariables[$this->nameStatics($f, $class, $lambda)] ?? [];
        foreach (Program::listStatics($f) as $name => $default) {
            $values[$name] = array_key_exists($name, $kept) ? $kept[$name] : ($default === null || ($this->isCommandLine && !$this->natives->getReflector()->text->isKnown($default, $f->class, false)) ? null : $this->evaluateIn($default, $f));
        }
        return $values;
    }

    /** @return array<string, mixed> the static variables of a closure as they are: null for one whose value PHP did not work out yet */
    public function showStatics(Lambda $lambda): array
    {
        $values = [];
        $kept = $this->staticVariables[$this->nameStatics($lambda->function, $lambda->function->class, $lambda)] ?? [];
        foreach (Program::listStatics($lambda->function) as $name => $default) {
            if (array_key_exists($name, $kept)) {
                $values[$name] = &$kept[$name];
            } else {
                $values[$name] = $default === null || !$this->natives->getReflector()->text->isKnown($default, $lambda->function->class, false) ? null : $this->evaluateIn($default, $lambda->function);
            }
        }
        return $values;
    }

    private function nameStatics(FunctionDef $f, ?ClassDef $class, ?Lambda $lambda): string
    {
        return $lambda === null || !$f->node instanceof Expr ? "{$class?->name}::{$f->name}" : 'lambda' . $this->identify($lambda);
    }

    /** @return \WeakMap<Lambda, int> */
    public function getLambdaIds(): \WeakMap
    {
        return $this->lambdaIds;
    }

    public function identify(Lambda $lambda): int
    {
        return $this->lambdaIds[$lambda] ??= ++$this->lambdaCount;
    }

    /** @param array<mixed> $items */
    private static function any(array $items, \Closure $test): bool
    {
        foreach ($items as $item) {
            if ($test($item)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<mixed> $items */
    private static function all(array $items, \Closure $test): bool
    {
        return !self::any($items, static fn (mixed $item) => !$test($item));
    }

    /** Whether a loop ends with this signal; otherwise its next round begins. */
    private function leaves(int $signal): bool
    {
        if (--$this->fuel < 0) {
            throw $this->unsupported('This does not finish: two million calls and loop rounds were made');
        }
        return $signal !== self::NORMAL && !($signal === self::CONTINUE && $this->levels === 1);
    }

    private function leave(int $signal): int
    {
        return $signal === self::RETURN || $signal === self::GOTO ? $signal : ($this->levels-- > 1 ? $signal : self::NORMAL);
    }

    private function foreach(Stmt\Foreach_ $n, Scope $s): int
    {
        if ($n->byRef) {
            if ($this->isCommandLine && $n->expr instanceof Expr\Variable && is_string($n->expr->name) && !array_key_exists($n->expr->name, $s->vars)) {
                $subject = $this->eval($n->expr, $s);
            } elseif (self::isPlace($n->expr)) {
                $subject = &$this->ref($n->expr, $s, false, 'reference');
            } elseif (self::isCall($n->expr)) {
                $subject = &$this->refCall($n->expr, $s, null);
            } else {
                $subject = $this->eval($n->expr, $s);
            }
            if (!is_array($subject) && !$subject instanceof Obj) {
                $this->warn('foreach() argument must be of type array|object, ' . Types::nameOf($subject) . ' given');
                return self::NORMAL;
            }
            $this->madeReferences = true;
            if ($subject instanceof Obj) {
                $items = $this->iterateByReference($subject, $s, $n->keyVar !== null);
            } else {
                $items = &$subject;
            }
            foreach ($items as $key => &$item) {
                $s->line = $n->getStartLine();
                $this->bindReference($n->valueVar, $item, $s);
                if ($n->keyVar !== null) {
                    $this->assign($n->keyVar, $key, $s);
                }
                if ($this->leaves($signal = $this->block($n->stmts, $s))) {
                    return $this->leave($signal);
                }
            }
            return self::NORMAL;
        }
        if (self::bindsParts($n->valueVar)) {
            $subject = &$this->ref($n->expr, $s);
            if (!is_array($subject)) {
                if (!$this->isCommandLine) {
                    throw $this->unsupported('foreach that takes references is only supported on arrays');
                }
                if (!$subject instanceof Obj) {
                    $this->warn('foreach() argument must be of type array|object, ' . get_debug_type($subject) . ' given');
                    return self::NORMAL;
                }
                $subject = $this->iteratePlaces($subject, $s);
            }
            foreach ($subject as $key => &$item) {
                $this->bindParts($n->valueVar, $item, $s);
                if ($n->keyVar !== null) {
                    $this->assign($n->keyVar, $key, $s);
                }
                if ($this->leaves($signal = $this->block($n->stmts, $s))) {
                    return $this->leave($signal);
                }
            }
            return self::NORMAL;
        }
        $subject = $this->eval($n->expr, $s);
        if (!is_array($subject) && !$subject instanceof Obj) {
            $this->warn('foreach() argument must be of type array|object, ' . Types::nameOf($subject) . ' given');
            return self::NORMAL;
        }
        foreach (is_array($subject) ? $subject : $this->iterate($subject, $s, false, $n->keyVar !== null) as $key => $item) {
            $s->line = $n->getStartLine();
            $this->assign($n->valueVar, $item, $s);
            if ($n->keyVar !== null) {
                $this->assign($n->keyVar, $key, $s);
            }
            if ($this->leaves($signal = $this->block($n->stmts, $s))) {
                return $this->leave($signal);
            }
        }
        return self::NORMAL;
    }

    /**
     * What a foreach by reference goes over in an object.
     *
     * @return \Generator<mixed, mixed>
     */
    private function &iterateByReference(Obj $value, Scope $s, bool $withKeys): \Generator
    {
        while (!$value instanceof GeneratorObj && $this->classOf($value)->isA('IteratorAggregate') && $this->classOf($value)->getMethod('getIterator')?->class?->isStub !== true) {
            $class = $this->classOf($value);
            $value = $this->callMethod($value, 'getIterator');
            if (!$value instanceof Obj || !$this->classOf($value)->isA('Traversable')) {
                throw $this->error('Exception', "Objects returned by {$class->name}::getIterator() must be traversable or implement interface Iterator");
            }
        }
        if ($value instanceof GeneratorObj) {
            $run = $value->run;
            if (!$run->byRef) {
                throw $this->error('Exception', 'You can only iterate a generator by-reference if it declared that it yields by-reference');
            }
            if ($run->fiber !== null && ($run->isDone || $run->hasAdvanced)) {
                throw $this->error('Exception', $run->isDone ? 'Cannot traverse an already closed generator' : 'Cannot rewind a generator that was already run');
            }
            $handle = Handle::take();
            for ($this->startGenerator($run); !$run->isDone; $this->resumeGenerator($run)) {
                $inner = self::innermost($run);
                yield $inner->key => $inner->value;
            }
            return;
        }
        $class = $this->classOf($value);
        if (($class->isA('ArrayObject') || $class->isA('ArrayIterator')) && $class->getMethod('current')?->class?->isStub !== false) {
            $iterator = $class->isA('ArrayObject') ? $this->callMethod($value, 'getIterator') : $value;
            for ($this->callMethod($iterator, 'rewind'); $this->isTruthy($this->callMethod($iterator, 'valid')); $this->callMethod($iterator, 'next')) {
                $key = $this->callMethod($iterator, 'key');
                yield $key => $this->itemOf($iterator, $key, true);
            }
            return;
        }
        if ($this->isCommandLine && $class->name === 'WeakMap') {
            $handle = Handle::take();
            foreach ($this->natives->walkWeak($value) as $key => &$place) {
                yield $key => $place;
            }
            return;
        }
        if ($class->isA('Traversable')) {
            throw $this->error('Error', 'An iterator cannot be used with foreach by reference');
        }
        if ($class->isStub && !$class->isA('stdClass')) {
            throw $this->lacking($class, "Iterating over {$class->name}", '');
        }
        $value = $this->realize($value);
        $value->rounds++;
        try {
            foreach ($this->walkSlots($value) as $key => $def) {
                $name = $def->name ?? self::plainKey($key);
                if ($def !== null && !$this->isVisible($def, $s->class)) {
                    continue;
                }
                if (isset($def->hooks['get'])) {
                    if (!$def->hooks['get']->byRef) {
                        throw $this->error('Error', "Cannot create reference to property {$class->name}::\${$name}");
                    }
                    $place = &$this->refProperty($value, (string) $name, $s, true);
                    yield $name => $place;
                    unset($place);
                } elseif (array_key_exists($key, $value->props)) {
                    if ($def?->isReadonly === true) {
                        throw $this->error('Error', "Cannot acquire reference to readonly property {$def->class->name}::\${$name}");
                    }
                    $place = &$value->props[$key];
                    if ($def?->type !== null) {
                        $this->held === null ? $this->typedReferences[] = [\WeakReference::create($value), $def, $key] : $this->held->add($value, $def, $key);
                    }
                    yield $name => $place;
                    unset($place);
                }
            }
            foreach ($this->hosts?->walk($value) ?? [] as $name => $shown) {
                yield $name => $shown; // what is written to it is lost
            }
        } finally {
            $value->rounds--;
        }
    }

    /**
     * The properties of an object by their keys, those too that it gets meanwhile.
     *
     * @return \Generator<int|string, PropertyDef|null>
     */
    private function walkSlots(Obj $object): \Generator
    {
        $seen = [];
        while (($new = array_diff_key($this->listSlots($object), $seen)) !== []) {
            foreach ($new as $key => $def) {
                $seen[$key] = true;
                yield $key => $def;
            }
        }
    }

    /**
     * @param bool $isBare whether only the number of rounds matters
     * @param bool $withKeys whether the keys are used: a foreach without them does not ask for them
     * @return \Generator<mixed, mixed>
     */
    /** @see iterate() */
    private bool $hidesCall = false;

    private function askLooped(Obj $object, string $method, bool $hides): mixed
    {
        $this->hidesCall = $hides;
        return $this->callMethod($object, $method);
    }

    /** Whether a loop over an object of the class asks no method of it, so that none is in a trace. */
    private function isLoopedInside(ClassDef $class): bool
    {
        if (!self::any(['RecursiveIteratorIterator', 'SplHeap', 'SplPriorityQueue', 'SplDoublyLinkedList'], $class->isA(...))) {
            return false;
        }
        foreach (['rewind', 'valid', 'current', 'key', 'next'] as $method) {
            if ($class->getMethod($method)?->class?->isStub !== true) {
                return false;
            }
        }
        return true;
    }

    public function iterate(mixed $value, ?Scope $s = null, bool $isBare = false, bool $withKeys = true): \Generator
    {
        if (is_array($value)) {
            yield from $value;
            return;
        }
        if ($this->isCommandLine && $value instanceof Obj && $value->class === 'WeakMap') {
            $handle = Handle::take();
            foreach ($this->natives->walkWeak($value) as $key => $one) {
                yield $key => $one;
            }
            return;
        }
        while ($value instanceof Obj && !$value instanceof GeneratorObj && ($class = $this->classOf($value))->isA('IteratorAggregate') && !HostObjects::isFile($class->getMethod('getIterator')->file ?? '')) {
            // The one that only this has goes before the handle below, so nothing else may hold it.
            $value = $this->callMethod($value, 'getIterator');
            if (!$value instanceof Obj || !$this->classOf($value)->isA('Traversable')) {
                throw $this->error('Exception', "Objects returned by {$class->name}::getIterator() must be traversable or implement interface Iterator");
            }
        }
        if ($value instanceof GeneratorObj) {
            $run = $value->run;
            if ($run->fiber !== null && ($run->isDone || $run->hasAdvanced)) {
                throw $this->error('Exception', $run->isDone ? 'Cannot traverse an already closed generator' : 'Cannot rewind a generator that was already run');
            }
            $handle = Handle::take(); // PHP makes an object for the loop
            for ($this->startGenerator($run); !$run->isDone; $this->resumeGenerator($run)) {
                $inner = self::innermost($run);
                yield $inner->key => $inner->value;
            }
            return;
        }
        if (!$value instanceof Obj) {
            throw $this->error('TypeError', Types::nameOf($value) . ' is not iterable');
        }
        $class = $this->classOf($value);
        if ($class->isA('IteratorAggregate') && HostObjects::isFile($class->getMethod('getIterator')->file ?? '')) {
            yield from $this->hosts?->iterate($value) ?? [];
            return;
        }
        $each = $class->getMethod('each_');
        if ($each?->class?->isStub === true) {
            yield from $this->iterate($this->call($each, [], $value, $class));
            return;
        }
        if ($class->isA('Iterator')) {
            $handle = Handle::take();
            $hides = $this->isCommandLine && $this->isLoopedInside($class);
            if ($hides && $class->getMethod('ready_') !== null) {
                $this->hidesCall = true;
                $this->callMethod($value, 'ready_');
            }
            for ($this->askLooped($value, 'rewind', $hides); $this->isTruthy($this->askLooped($value, 'valid', $hides)); $this->askLooped($value, 'next', $hides)) {
                if ($isBare) {
                    yield null;
                    continue;
                }
                $current = $this->askLooped($value, 'current', $hides);
                yield ($withKeys ? $this->askLooped($value, 'key', $hides) : null) => $current;
            }
            return;
        }
        if ($class->isStub && !$class->isA('stdClass')) {
            if ($value instanceof Lambda) {
                return;
            }
            throw $this->lacking($class, "Iterating over {$class->name}", '');
        }
        $value = $this->realize($value);
        $value->rounds++;
        try {
            foreach ($this->walkSlots($value) as $key => $def) {
                if ($def !== null && isset($def->hooks['get']) && $this->isVisible($def, $s?->class)) {
                    yield $def->name => $this->getProperty($value, $def->name, $s);
                } elseif (array_key_exists($key, $value->props) && ($def === null || $this->isVisible($def, $s?->class))) {
                    $name = $def->name ?? self::plainKey($key);
                    if ($def === null && is_string($name) && str_starts_with($name, "\0")) {
                        $name = substr($name, (int) strrpos($name, "\0") + 1);
                    }
                    if ($def === null && $s?->class !== null && $this->isCommandLine && ($this->locate($class, (string) $name, $s->class)[0]?->isStatic ?? true) === false) {
                        continue; // here the name is that of a private property
                    }
                    yield $name => $value->props[$key];
                }
            }
            yield from $this->hosts?->walk($value) ?? [];
        } finally {
            $value->rounds--;
        }
    }

    private function switch(Stmt\Switch_ $n, Scope $s): int
    {
        $subject = $this->eval($n->cond, $s);
        $start = null;
        foreach ($n->cases as $index => $case) {
            if ($case->cond !== null && $this->compare('==', $subject, $this->eval($case->cond, $s))) {
                $start = $index;
                break;
            }
        }
        if ($start === null) {
            foreach ($n->cases as $index => $case) {
                $start = $case->cond === null ? $index : $start;
            }
        }
        foreach ($start === null ? [] : array_slice($n->cases, $start) as $case) {
            $signal = $this->block($case->stmts, $s);
            if ($signal !== self::NORMAL) {
                return $this->leave($signal);
            }
        }
        return self::NORMAL;
    }

    private function try(Stmt\TryCatch $n, Scope $s): int
    {
        $signal = self::NORMAL;
        $pending = null;
        $body = $this->enters ? self::findBranch($n, $s) ?? $n->stmts : $n->stmts;
        $s->tries++;
        try {
            $signal = $this->block($body, $s);
        } catch (Closing $closing) {
            $pending = $closing;
        } catch (Thrown $thrown) {
            if ($this->dying !== [] && ($this->destroysAtOnce || !$s->isStub)) {
                try {
                    $this->destroy(false, $thrown);
                } catch (Thrown $thrown) {
                }
            }
            $pending = $thrown;
            foreach ($body === $n->stmts ? $n->catches : [] as $catch) {
                if (!self::any($catch->types, fn (Node\Name $type) => $this->isInstance($thrown->object, $type->toString()))) {
                    continue;
                }
                $pending = null;
                $this->isShort = false;
                if ($this->isPage) {
                    $this->caught = $thrown->object;
                }
                if ($catch->var !== null) {
                    $s->line = $this->isCommandLine ? $catch->getStartLine() : $s->line;
                    try {
                        if ($this->held !== null && $this->held->holders !== [] && is_string($catch->var->name)) {
                            $this->held->convert($s->vars, $catch->var->name, $thrown->object, true);
                        }
                        $this->assign($catch->var, $thrown->object, $s);
                    } catch (Thrown $other) {
                        $pending = $other;
                        break;
                    }
                }
                unset($thrown); // what the program lets go of is gone, and its number free
                try {
                    $signal = $this->block($catch->stmts, $s);
                } catch (Thrown|Closing $other) {
                    $pending = $other;
                }
                break;
            }
        }
        $s->tries--;
        if ($n->finally !== null) {
            [$return, $levels, $line, $isChecked] = [$s->return, $this->levels, $s->line, $s->isChecked];
            try {
                $ending = $this->block($n->finally->stmts, $s);
            } catch (Thrown $other) {
                if ($pending instanceof Thrown) {
                    self::chain($other->object, $pending->object);
                }
                throw $other;
            } catch (Closing $closing) {
                throw $closing->hasRun && $pending instanceof Thrown ? $pending : $closing;
            }
            if ($pending instanceof Closing) {
                $pending->hasRun = true;
            }
            if ($ending !== self::NORMAL) {
                $s->discarded = $pending instanceof Thrown ? $pending->object : null;
                return $ending;
            }
            [$s->return, $this->levels, $s->line, $s->isChecked] = [$return, $levels, $line, $isChecked];
        }
        if ($pending !== null) {
            throw $pending;
        }
        return $signal;
    }

    /** Whether these offsets are of a property that `__get` gives. PHP does not ask `__isset` before it unsets one of them. */
    private function isMagicRead(Expr $e, Scope $s): bool
    {
        while ($e instanceof Expr\ArrayDimFetch) {
            $e = $e->var;
        }
        if (!$e instanceof Expr\PropertyFetch || !$e->name instanceof Node\Identifier) {
            return false;
        }
        $object = $this->quiet($e->var, $s);
        if (!$object instanceof Obj) {
            return false;
        }
        $class = $this->classOf($object);
        $def = $class->properties[$e->name->name] ?? null;
        return $class->getMethod('__get') !== null && ($def === null ? !array_key_exists($e->name->name, $object->props) : !$this->canSee($def->visibility, $def, $s->class));
    }

    /** The place of an offset, without making those that are not there. */
    private function &refExisting(Expr $e, Scope $s): mixed
    {
        $nothing = null;
        if (!$e instanceof Expr\ArrayDimFetch || $e->dim === null) {
            $place = &$this->ref($e, $s);
            return $place;
        }
        $base = &$this->refExisting($e->var, $s);
        if ($base === null) {
            return $nothing;
        }
        $key = $this->eval($e->dim, $s);
        if ($base instanceof Obj) {
            if (!$this->isInstance($base, 'ArrayAccess')) {
                throw $this->error('Error', "Cannot use object of type {$base->class} as array");
            }
            $value = $this->callMethod($base, 'offsetGet', [$key]);
            return $value;
        }
        if (!is_array($base)) {
            throw $this->error('Error', is_string($base) ? 'Cannot unset string offsets' : 'Cannot unset offset in a non-array variable');
        }
        $key = $this->toKey($key);
        if (!array_key_exists($key, $base)) {
            return $nothing;
        }
        return $base[$key];
    }

    /** Whether the variable is not there from which unset() would take something. */
    private function lacksVariable(Expr $e, Scope $s, bool $isQuiet = false): bool
    {
        while ($e instanceof Expr\ArrayDimFetch || $e instanceof Expr\PropertyFetch) {
            $e = $e->var;
        }
        if ($e instanceof Expr\Variable && is_string($e->name) && $e->name !== 'this' && $e->name !== 'GLOBALS' && !isset(self::SUPERGLOBALS[$e->name]) && !array_key_exists($e->name, $s->vars)) {
            $isQuiet || $this->warn("Undefined variable \${$e->name}");
            return true;
        }
        return false;
    }

    private function unset(Expr $e, Scope $s): void
    {
        if ($e instanceof Expr\PropertyFetch && $this->isCommandLine) {
            if ($this->lacksVariable($e->var, $s, $e->var instanceof Expr\Variable)) {
                return;
            }
            if ($e->var instanceof Expr\ArrayDimFetch && is_string($this->quiet($e->var->var, $s))) {
                throw $this->error('Error', Places::OF_TEXT['object']);
            }
            $object = $this->evalOwner($e->var, $s, 'unset');
            $name = $this->memberName($e->name, $s);
            if ($object instanceof Obj) {
                $this->unsetProperty($object, $name, $s);
            }
            return;
        }
        if ($e instanceof Expr\PropertyFetch) {
            $object = $this->eval($e->var, $s);
            $this->unsetProperty($object instanceof Obj ? $object : throw $this->unsupported('This unset() is not supported'), $this->memberName($e->name, $s), $s);
            return;
        }
        if ($e instanceof Expr\Variable) {
            $name = $this->variableName($e, $s);
            if ($this->isCommandLine && isset(self::SUPERGLOBALS[$name]) && $this->globals !== null) {
                $this->bringGlobal($name);
                unset($this->globals->vars[$name]);
                return;
            }
            unset($s->vars[$name]);
            if ($s === $this->globals) {
                unset($this->shared[$name]);
            }
            return;
        }
        if ($e instanceof Expr\ArrayDimFetch && $e->dim !== null) {
            if ($this->isCommandLine && $this->lacksVariable($e->var, $s)) {
                return;
            }
            $e = $this->isCommandLine ? $this->freeze($e, $s, 'unset') : $e;
            if (!$e instanceof Expr\ArrayDimFetch || $e->dim === null) {
                return;
            }
            for ($at = $e->var; $this->isCommandLine && $at instanceof Expr\ArrayDimFetch && $at->var instanceof Expr\ArrayDimFetch && $at->var->dim !== null; $at = $at->var) {
                $value = $this->quiet($at->var->var, $s);
                if (is_scalar($value) && $value !== false) {
                    throw $this->error('Error', match (true) {
                        !is_string($value) => 'Cannot unset offset in a non-array variable',
                        is_numeric($this->eval($at->var->dim, $s)) => 'Cannot use string offset as an array',
                        default => 'Cannot unset string offsets',
                    });
                }
            }
            $outer = $this->isCommandLine && $e->var instanceof Expr\ArrayDimFetch ? $this->quiet($e->var->var, $s) : null;
            if ($outer === false) {
                $this->deprecate('Automatic conversion of false to array is deprecated');
                return;
            }
            if ($this->isCommandLine && $e->var instanceof Expr\ArrayDimFetch && $e->var->dim !== null) {
                $at = $outer === null ? null : $this->eval($e->var->dim, $s);
                if (is_string($outer)) {
                    $this->refuseTextUnset($at instanceof Obj || is_array($at) || self::isResource($at) ? '' : $at);
                }
                if (self::isResource($outer)) {
                    throw $this->error('Error', 'Cannot unset offset in a non-array variable');
                }
                $isPlain = $outer instanceof Obj && $this->isPlainArray($outer);
                if (is_array($outer) || $isPlain) {
                    $at = $this->arrayKey($isPlain ? $this->toKey($at, "on {$outer->class}", 'unset') : $at);
                    $items = $isPlain ? $this->itemsOf($outer, $at) : $outer;
                    if (is_array($items) && !array_key_exists($at, $items)) {
                        $isPlain ? $this->warn("Indirect modification of overloaded element of {$outer->class} has no effect", E_NOTICE) : null;
                        return;
                    }
                    unset($items);
                    $e = new Expr\ArrayDimFetch(new Expr\ArrayDimFetch($e->var->var, new Literal($at, []), $e->var->getAttributes()), $e->dim, $e->getAttributes());
                }
            }
            if (is_scalar($outer)) {
                throw $this->error('Error', is_string($outer) ? (is_numeric($this->eval($e->var->dim ?? $e->dim, $s)) ? 'Cannot use string offset as an array' : 'Cannot unset string offsets') : 'Cannot unset offset in a non-array variable');
            }
            $isMagic = $this->isMagicRead($e->var, $s);
            $isHeld = !$isMagic && $this->isCommandLine && $e->var instanceof Expr\ArrayDimFetch && $this->findRoot($e->var, $s) instanceof Obj;
            if (!$isMagic && !$isHeld && $this->quiet($e->var, $s) === null) {
                return;
            }
            if ($isMagic) {
                $base = &$this->refExisting($e->var, $s);
                if ($base === null) {
                    return;
                }
            } else {
                $base = &$this->ref($e->var, $s);
                if ($isHeld && $base === null) {
                    return;
                }
            }
            $key = $this->eval($e->dim, $s);
            if ($base instanceof Obj) {
                if ($this->isCommandLine && $key instanceof Obj && $this->isPlainStorage($base, 'offsetUnset')) {
                    $this->callMethod($base, 'drop_', [$key]);
                    return;
                }
                if (!$this->isInstance($base, 'ArrayAccess')) {
                    throw $this->error('Error', "Cannot use object of type {$base->class} as array");
                }
                $this->callMethod($base, 'offsetUnset', [$key]);
            } elseif (is_array($base)) {
                unset($base[$this->toKey($key, 'on array', 'unset')]);
            } else {
                $base === false ? $this->deprecate('Automatic conversion of false to array is deprecated') : throw $this->error('Error', is_string($base) ? 'Cannot unset string offsets' : 'Cannot unset offset in a non-array variable');
            }
            return;
        }
        if ($e instanceof Expr\StaticPropertyFetch && $this->isCommandLine) {
            throw $this->error('Error', "Attempt to unset static property {$this->showClass($this->resolve($e->class, $s)->name)}::\$" . ($e->name instanceof Node\VarLikeIdentifier ? $e->name->name : $this->toString($this->eval($e->name, $s))));
        }
        throw $this->unsupported('This unset() is not supported');
    }

    private function unsetProperty(Obj $object, string $name, Scope $s): void
    {
        if ($object->isBag && !$this->hasOwn($object, $name, $s)) {
            $this->callMethod($object, 'offsetUnset', [$name]);
            return;
        }
        if ($this->hosts?->owns($object, $name) === true) {
            $this->hosts->remove($object, $name);
            return;
        }
        $class = $this->classOf($object);
        [$def, $key] = $this->locate($class, $name, $s->class);
        if ($class->isEnum()) {
            throw $this->error('Error', "Cannot unset " . (array_key_exists($name, $object->props) ? 'readonly' : 'dynamic') . " property {$class->name}::\${$name}");
        }
        if ($object->lazy !== null && ($def === null || $def->hooks === []) && !$this->isAnswered($object, $name, $s, '__unset', 'none')) {
            $this->wake($object, $name);
        }
        if ($object->instance !== null && ($instance = $this->behind($object, $name, $s, 'unset', 'none')) !== null) {
            $this->passOn($object, $instance, $name, 'unset', fn (Obj $instance) => $this->unsetProperty($instance, $name, $s));
            return;
        }
        if ($def?->isStatic === true && $this->canSee($def->visibility, $def, $s->class)) {
            $this->warn("Accessing static property {$class->name}::\${$name} as non static", E_NOTICE);
            $def = null;
        }
        $isHidden = $def === null ? !array_key_exists($key, $object->props) : !$this->canSee($def->visibility, $def, $s->class) || isset($object->gone[$name]);
        $guard = spl_object_id($object) . "::unset::{$name}";
        if ($isHidden && $class->getMethod('__unset') !== null && !isset($this->guards[$guard])) {
            $this->guards[$guard] = true;
            try {
                $this->callMethod($object, '__unset', [$name]);
            } finally {
                unset($this->guards[$guard]);
            }
            return;
        }
        if ($def === null && str_starts_with($name, "\0")) {
            throw $this->error('Error', 'Cannot access property starting with "\0"');
        }
        if ($def !== null && !$this->canSee($def->visibility, $def, $s->class)) {
            throw $this->error('Error', "Cannot access {$def->visibility} property {$class->name}::\${$name}");
        }
        if ($def !== null && $def->hooks !== []) {
            throw $this->error('Error', "Cannot unset hooked property {$class->name}::\${$name}");
        }
        if ($def !== null && $def->isReadonly && (array_key_exists($key, $object->props) || $s->class !== $def->class) && !isset($this->cloning[spl_object_id($object)][$name])) {
            throw $this->error('Error', array_key_exists($key, $object->props) ? "Cannot unset readonly property {$def->class->name}::\${$name}" : 'Cannot unset ' . (PHP_VERSION_ID < 80400 ? '' : ($def->writeVisibility === 'private' ? 'private' : 'protected') . '(set) ') . "readonly property {$def->class->name}::\${$name} from " . $this->describeScope($s));
        }
        if ($def !== null && !$this->canSee($def->writeVisibility, $def, $s->class)) {
            throw $this->error('Error', "Cannot unset {$def->writeVisibility}(set) property {$def->class->name}::\${$name} from " . $this->describeScope($s));
        }
        if ($def?->isStatic === true) {
            $this->warn("Accessing static property {$class->name}::\${$name} as non static", E_NOTICE);
            $def = null;
        }
        unset($object->props[$key]);
        if ($def !== null) {
            $object->gone[$name] = true;
        }
    }

    /** Whether PHP does not call the method for an element of it, as a class of the program changed neither this method nor getHash(). */
    private function isPlainStorage(Obj $object, string $method): bool
    {
        if ($this->isInstance($object, 'MultipleIterator')) {
            return true;
        }
        return $this->isInstance($object, 'SplObjectStorage')
            && $this->classOf($object)->getMethod($method)?->class?->isStub === true
            && $this->classOf($object)->getMethod('getHash')?->class?->isStub === true;
    }

    // Generators

    private function makeGenerator(FunctionDef $f, Scope $s): GeneratorObj
    {
        $run = new GeneratorRun(function (GeneratorRun $run) use ($f, $s): void {
            $this->current = $s;
            try {
                $this->refuseGoto($this->block($f->body ?? [], $s), $s);
                $run->result = $s->return;
            } catch (\Throwable $error) {
                if (!$this->fibers->releaseInner($error)) {
                    throw $error;
                }
            }
            $s->vars = [];
        }, $s, $this->name($f), $f->byRef);
        $s->generator = $run;
        $this->mortals[$run] = true;
        if ($this->isCommandLine) {
            return new GeneratorObj($run, PHP_VERSION_ID < 80400 ? $this->bury(...) : $this->closeGenerator(...));
        }
        $unfinished = $this->unfinished;
        $unfinished[$run] = null;
        return new GeneratorObj($run, function (GeneratorRun $run) use ($unfinished): void {
            // One that the host finds in a cycle by itself waits for the end of its process.
            if ($unfinished === $this->unfinished && !gc_status()['running']) {
                unset($unfinished[$run]);
                $this->bury($run);
            }
        });
    }

    /** Runs the body up to its first yield, unless it already did. */
    private function startGenerator(GeneratorRun $run): void
    {
        if ($run->fiber === null) {
            $run->fiber = $this->fibers->create($run->body, 'A generator');
            $this->switchTo($run, static fn (\Fiber $fiber) => $fiber->start($run));
        }
        $this->leaveInner($run);
    }

    /**
     * Leaves the `yield from` of a generator that ended meanwhile: others may use it too.
     *
     * @param bool $goesOn whether the one that is left goes on now. It waits with the last value where somebody else had the inner one end.
     */
    private function leaveInner(GeneratorRun $run, bool $goesOn = false): void
    {
        while ($run->inner !== null && !$run->isDone) {
            $inner = $run->inner->run;
            $this->leaveInner($inner, $goesOn);
            if (!$inner->isDone) {
                return;
            }
            $run->inner = null;
            if ($inner->hasFailed) {
                [$saved, $run->scope->caller, $run->scope->through, $this->current] = [$this->current, $this->current, $this->running[array_key_last($this->running) ?? -1] ?? null, $run->scope];
                try {
                    $run->toThrow = new Thrown($this->instantiate($this->need('ClosedGeneratorException'), ['Generator yielded from aborted, no return value available']));
                } finally {
                    $this->current = $saved;
                }
                $this->switchTo($run, static fn (\Fiber $fiber) => $fiber->resume());
                continue;
            }
            [$run->sent, $run->hasResult] = [$inner->result, true];
            $run->setValue($inner->value);
            if (!$goesOn) {
                return;
            }
            $this->switchTo($run, static fn (\Fiber $fiber) => $fiber->resume());
        }
    }

    /** Goes on to the next yield. What is sent or thrown goes to the innermost generator. */
    private function resumeGenerator(GeneratorRun $run, mixed $sent = null, ?Thrown $toThrow = null): void
    {
        $this->startGenerator($run);
        if ($run->isDone) {
            if ($toThrow !== null) {
                throw $toThrow;
            }
            return;
        }
        $run->hasAdvanced = true;
        $this->leaveInner($run);
        if ($run->isDone) {
            return;
        }
        if ($run->inner !== null) {
            [$saved, $run->scope->caller, $run->scope->through] = [$this->current, $this->current, $this->running[array_key_last($this->running) ?? -1] ?? null];
            $this->current = $run->scope;
            try {
                $this->resumeGenerator($run->inner->run, $sent, $toThrow);
            } catch (Thrown $thrown) {
                $this->current = $saved;
                [$run->inner, $run->toThrow] = [null, $thrown];
                $this->switchTo($run, static fn (\Fiber $fiber) => $fiber->resume());
            } finally {
                $this->current = $saved;
                $run->scope->caller = $run->scope->through = null;
            }
            $this->leaveInner($run, true);
            return;
        }
        if (!$run->hasResult) {
            $run->sent = $sent;
        }
        $run->toThrow = $toThrow;
        $this->switchTo($run, static fn (\Fiber $fiber) => $fiber->resume());
        $this->leaveInner($run, true);
    }

    /** Runs the `finally` blocks of a generator that the program dropped, as PHP does. PHP 8.3 cannot go to its fiber from a destructor of the host, so there it is buried first. */
    private function closeGenerator(GeneratorRun $run): void
    {
        if ($run->isRunning) {
            // It is in a fiber that stopped, and ends with it.
            $run->isClosing = true;
            return;
        }
        if ($run->fiber?->isSuspended() === true && !gc_status()['running'] && !$this->isOver) {
            $run->isClosing = true;
            [$run->inner, $run->toThrow] = [null, new Closing()];
            try {
                $this->switchTo($run, static fn (\Fiber $fiber) => $fiber->resume());
            } catch (Closing) {
            }
        }
        $run->isDone = true;
        $run->scope->vars = [];
    }

    private function switchTo(GeneratorRun $run, \Closure $go): void
    {
        $fiber = $run->fiber ?? throw new \LogicException('The generator was not started');
        if ($run->isRunning || $fiber->isRunning() || ($fiber->isStarted() && !$fiber->isSuspended() && !$fiber->isTerminated())) {
            throw $this->error('Error', 'Cannot resume an already running generator');
        }
        [$saved, $depth, $running, $run->isRunning] = [$this->current, $this->depth, $this->running, true];
        $run->scope->caller = $saved;
        $run->scope->through = $this->running[array_key_last($this->running) ?? -1] ?? null;
        try {
            $go($fiber);
            while ($this->isPaused || $this->fibers->isSuspending) {
                if ($this->isPaused) {
                    \Fiber::suspend();
                } else {
                    $this->fibers->pauseOuter($fiber);
                }
                $fiber->resume();
            }
        } catch (\Throwable $error) {
            $run->isDone = $run->hasFailed = true;
            $run->scope->vars = [];
            if ($error instanceof Thrown && $this->isCommandLine && $this->dying !== [] && $this->destroysAtOnce) {
                $this->destroy(false, $error);
            }
            throw $error;
        } finally {
            [$this->current, $this->depth, $this->running, $run->isRunning] = [$saved, $depth, $running, false];
            // What called it has the generator in a variable, and each would keep the other.
            $run->scope->caller = $run->scope->through = null;
        }
        if ($fiber->isTerminated()) {
            // Its last value stays: one with a `yield from` it may still give that.
            $run->isDone = true;
        }
    }

    /** The one whose key and value a generator gives now. */
    private static function innermost(GeneratorRun $run): GeneratorRun
    {
        while ($run->inner !== null) {
            $run = $run->inner->run;
        }
        return $run;
    }

    /** @param array<int|string, mixed> $args */
    private function generatorMethod(GeneratorObj $generator, string $name, array $args): mixed
    {
        if ($this->isCommandLine) {
            $this->running[] = [$this->current, $name, $args, 'Generator'];
        }
        try {
            return $this->runGenerator($generator->run, $name, $args);
        } finally {
            array_pop($this->running);
        }
    }

    /** @param array<int|string, mixed> $args */
    private function runGenerator(GeneratorRun $run, string $name, array $args): mixed
    {
        $lower = strtolower($name);
        $wanted = ['current' => 0, 'key' => 0, 'next' => 0, 'valid' => 0, 'rewind' => 0, 'send' => 1, 'throw' => 1, 'getreturn' => 0][$lower] ?? throw $this->error('Error', "Call to undefined method Generator::{$name}()");
        if (count($args) !== $wanted) {
            throw $this->error('ArgumentCountError', "Generator::{$name}() expects exactly {$wanted} argument" . ($wanted === 1 ? '' : 's') . ', ' . count($args) . ' given');
        }
        $value = $wanted === 0 ? null : $args[array_key_first($args)];
        if ($lower === 'throw' && !($value instanceof Obj && $this->isInstance($value, 'Throwable'))) {
            throw $this->error('TypeError', 'Generator::throw(): Argument #1 ($exception) must be of type Throwable, ' . Types::nameOf($value) . ' given');
        }
        $this->startGenerator($run);
        switch ($lower) {
            case 'current':
                return $run->isDone ? null : self::innermost($run)->value;
            case 'key':
                return $run->isDone ? null : self::innermost($run)->key;
            case 'next':
                $this->resumeGenerator($run);
                return null;
            case 'valid':
                return !$run->isDone;
            case 'rewind':
                return $run->hasAdvanced ? throw $this->error('Exception', 'Cannot rewind a generator that was already run') : null;
            case 'send':
                $this->resumeGenerator($run, $value);
                return self::innermost($run)->value;
            case 'throw':
                $this->resumeGenerator($run, null, $value instanceof Obj ? new Thrown($value) : null);
                return self::innermost($run)->value;
            default:
                return $run->isDone && !$run->hasFailed ? $run->result : throw $this->error('Exception', "Cannot get return value of a generator that hasn't returned");
        }
    }

    /** @param bool|null $hasKey null for `yield from`, whose keys do not count for the next automatic one */
    private function &refYielded(Expr $e, Scope $s): mixed
    {
        if (self::isPlace($e)) {
            $this->madeReferences = true;
            return $this->ref($e, $s, true);
        }
        if (self::isCall($e)) {
            return $this->refCall($e, $s, 'Only variable references should be yielded by reference');
        }
        $value = $this->eval($e, $s);
        $this->warn('Only variable references should be yielded by reference', E_NOTICE);
        return $value;
    }

    private function yield(mixed $key, mixed &$value, ?bool $hasKey, Scope $s): mixed
    {
        $run = $s->generator ?? throw new \LogicException('yield outside a generator');
        if ($hasKey === false) {
            $key = $run->nextKey++;
        } elseif ($hasKey === true && is_int($key) && $key >= $run->nextKey) {
            $run->nextKey = $key + 1;
        }
        return $this->suspend($run, $key, $value);
    }

    private function suspend(GeneratorRun $run, mixed $key, mixed &$value): mixed
    {
        if ($run->isClosing) {
            throw $this->error('Error', 'Cannot yield from finally in a force-closed generator');
        }
        [$run->key, $run->sent] = [$key, null];
        unset($run->value);
        $run->value = &$value;
        unset($value);
        [$depth, $silence] = [$this->depth, $this->silence];
        $this->silence = 0;
        \Fiber::suspend();
        $this->current = $run->scope;
        $this->silence = $silence;
        $run->hasResult = false;
        if ($run->toThrow !== null) {
            [$toThrow, $run->toThrow] = [$run->toThrow, null];
            throw $toThrow;
        }
        return $run->sent;
    }

    private function yieldFrom(mixed $from, Scope $s): mixed
    {
        $run = $s->generator ?? throw new \LogicException('yield outside a generator');
        if ($run->isClosing) {
            throw $this->error('Error', 'Cannot use "yield from" in a force-closed generator');
        }
        if (!is_array($from) && !($from instanceof Obj && $this->isInstance($from, 'Traversable'))) {
            throw $this->error('Error', 'Can use "yield from" only with arrays and Traversables');
        }
        while ($from instanceof Obj && !$from instanceof GeneratorObj && $this->isInstance($from, 'IteratorAggregate')) {
            $from = $this->callMethod($from, 'getIterator');
        }
        if (!$from instanceof GeneratorObj) {
            foreach ($this->iterate($from, $s) as $key => $value) {
                $this->yield($key, $value, null, $s);
            }
            return null;
        }
        if ($from->run->hasFailed) {
            throw $this->error('Error', 'Generator passed to yield from was aborted without proper return and is unable to continue');
        }
        for ($inner = $from; $inner !== null; $inner = $inner->run->inner) {
            if ($inner->run === $run) {
                throw $this->error('Error', 'Impossible to yield from the Generator being currently run');
            }
        }
        $run->inner = $this->isCommandLine ? $from : null;
        try {
            $this->startGenerator($from->run);
        } finally {
            $run->inner = null;
        }
        if ($from->run->isDone) {
            return $from->run->result;
        }
        $run->inner = $from;
        unset($from, $inner);
        $nothing = null;
        return $this->suspend($run, null, $nothing);
    }

    // Expressions

    private function isTrue(Expr $e, Scope $s): bool
    {
        $value = $this->eval($e, $s);
        return is_bool($value) ? $value : $this->isTruthy($value);
    }

    public function isTruthy(mixed $value): bool
    {
        if ($this->xml !== null && $value instanceof Obj && $this->isXml($value)) {
            return $this->callMethod($value, 'cast_', ['bool']);
        }
        return $value instanceof Obj && $value->host !== null ? (bool) $value->host : (bool) $value;
    }

    /** What SimpleXML knows, from the first document on. */
    public ?XmlDocuments $xml = null;
    /** Whether libxml_use_internal_errors() is on, and what is wrong with the documents since then. */
    public bool $keepsXmlErrors = false;
    /** @var list<array<string, int|string>> */
    public array $xmlErrors = [];
    /** @var ?array<string, int|string> also when they are not kept */
    public ?array $lastXmlError = null;

    /** Whether it is an element of SimpleXML, which is a text, a number or an array where one is needed. */
    public function isXml(mixed $value): bool
    {
        return $this->xml !== null && $value instanceof Obj && $this->classOf($value)->isA('SimpleXMLElement');
    }

    /** @param array<Expr> $exprs */
    private function evalAll(array $exprs, Scope $s, bool $isUsed = false): mixed
    {
        $value = null;
        $last = $isUsed ? array_key_last($exprs) : null;
        foreach ($exprs as $key => $expr) {
            if ($this->isCommandLine && $key !== $last) {
                $this->unused = $expr;
            }
            $value = $this->eval($expr, $s);
        }
        return $value;
    }

    private function variableName(Expr\Variable $e, Scope $s): string
    {
        return is_string($e->name) ? $e->name : $this->toString($this->eval($e->name, $s));
    }

    private function memberName(Node $name, Scope $s): string
    {
        return $name instanceof Node\Identifier ? $name->name : $this->toString($this->eval($name instanceof Expr ? $name : throw $this->unsupported('This name is not supported'), $s));
    }

    /** What a program has most of comes first and by itself, which makes it a third faster: the rest needs many variables. */
    public function eval(Expr $e, Scope $s): mixed
    {
        switch ($e::class) {
            case Expr\Variable::class:
                $name = $e->name;
                return is_string($name) && array_key_exists($name, $s->vars) ? $s->vars[$name] : $this->evalOther($e, $s);
            case Scalar\Int_::class:
            case Scalar\String_::class:
            case Literal::class:
                return $e->value;
            case Expr\PropertyFetch::class:
            case Expr\ArrayDimFetch::class:
            case Expr\MethodCall::class:
                $saved = $this->isShort;
                $this->isShort = false;
                $value = $this->link($e, $s);
                $this->isShort = $saved;
                return $value;
            case Expr\FuncCall::class:
                return $this->functionCall($e, $s);
            case Expr\PostInc::class:
            case Expr\PreInc::class:
                $name = $e->var instanceof Expr\Variable ? $e->var->name : null;
                $old = is_string($name) ? $s->vars[$name] ?? null : null;
                if (is_int($old) && $old !== PHP_INT_MAX && !isset(self::SUPERGLOBALS[$name])) {
                    $s->vars[$name] = $old + 1;
                    return $e instanceof Expr\PreInc ? $old + 1 : $old;
                }
                return $this->step($e, $s);
            case Expr\BinaryOp\Plus::class:
            case Expr\BinaryOp\Minus::class:
            case Expr\BinaryOp\Mod::class:
            case Expr\BinaryOp\Concat::class:
            case Expr\BinaryOp\Identical::class:
            case Expr\BinaryOp\NotIdentical::class:
            case Expr\BinaryOp\Smaller::class:
            case Expr\BinaryOp\Greater::class:
                return $this->evalBinary($e, $s);
        }
        return $this->evalOther($e, $s);
    }

    /** `++` and `--`. */
    private function step(Expr\PreInc|Expr\PreDec|Expr\PostInc|Expr\PostDec $e, Scope $s): mixed
    {
        $target = $this->freeze($e->var, $s, 'step');
        if ($target instanceof Expr\PropertyFetch && $this->isCommandLine) {
            $target = $this->holdObject($target, $s);
            $this->refuseStep($target, $s);
        }
        if ($target instanceof Expr\StaticPropertyFetch) {
            $this->locateStatic($target, $s, 'indirectly modify');
        }
        $isUp = $e instanceof Expr\PreInc || $e instanceof Expr\PostInc;
        if ($this->isCommandLine && $target instanceof Expr\ArrayDimFetch) {
            $target = $this->holdElement($target, $s, 'step');
        }
        $old = $new = $this->eval($target, $s);
        if ($old instanceof Obj && $this->hosts?->operate($old, 1) !== null) {
            $new = $this->assign($target, $this->operate($isUp ? '+' : '-', $old, 1), $s);
            return $e instanceof Expr\PreInc || $e instanceof Expr\PreDec ? $new : $old;
        }
        if ($old instanceof Obj) {
            throw $this->error('TypeError', 'Cannot ' . ($isUp ? 'in' : 'de') . "crement {$this->showClass($old->class)}");
        }
        try {
            if ($e instanceof Expr\PreInc || $e instanceof Expr\PostInc) {
                $new++;
            } else {
                $new--;
            }
        } catch (\Error $error) {
            throw $this->translate($error);
        }
        if (is_int($old) && is_float($new) && $this->held !== null && $this->held->holders !== []) {
            $limit = $this->findHeld($target, $s, false);
            if ($limit !== null) {
                throw $this->error('TypeError', 'Cannot ' . ($isUp ? 'in' : 'de') . "crement a reference held by {$this->held->describe($limit)} past its " . ($isUp ? 'maximal' : 'minimal') . ' value');
            }
        }
        if (is_int($old) && is_float($new) && ($target instanceof Expr\PropertyFetch || $target instanceof Expr\StaticPropertyFetch)) {
            $this->checkStep($target, $isUp, $s);
        }
        $new = $this->assign($target, $new, $s);
        unset($s->vars[' place']);
        return $e instanceof Expr\PreInc || $e instanceof Expr\PreDec ? $new : $old;
    }

    /** `+=` and the like. */
    private function assignOperation(Expr\AssignOp $e, Scope $s): mixed
    {
        $target = $this->freeze($e->var, $s, 'step');
        $right = $this->eval($e->expr, $s);
        $target = $this->isCommandLine && $target instanceof Expr\PropertyFetch ? $this->holdObject($target, $s) : $target;
        if ($this->isCommandLine && $target instanceof Expr\PropertyFetch && !($object = $this->eval($target->var, $s)) instanceof Obj) {
            throw $this->error('Error', "Attempt to assign property \"{$this->memberName($target->name, $s)}\" on " . Types::nameOf($object));
        }
        if ($this->isCommandLine && $target instanceof Expr\PropertyFetch) {
            $this->makeProperty($object, $this->memberName($target->name, $s), $s);
        }
        if ($target instanceof Expr\StaticPropertyFetch) {
            $this->locateStatic($target, $s, 'indirectly modify');
        }
        $target = $this->isCommandLine && $target instanceof Expr\ArrayDimFetch ? $this->holdElement($target, $s, 'operator') : $target;
        $left = $this->eval($target, $s);
        try {
            $value = $this->operate(self::getOperator($e), $left, $right);
        } catch (Thrown $thrown) {
            if (!$this->isCommandLine && ($e->var instanceof Expr\PropertyFetch || $e->var instanceof Expr\StaticPropertyFetch) && $this->classOf($thrown->object)->isA('Error')) {
                throw $this->halt("PHP throws {$thrown->object->class} here ({$thrown->object->props['message']}), but some versions set the property to 0 first");
            }
            unset($s->vars[' place']);
            throw $thrown;
        }
        $value = $this->assign($target, $value, $s);
        unset($s->vars[' place']);
        return $value;
    }

    private function evalBinary(Expr\BinaryOp $e, Scope $s): mixed
    {
        // PHP reads a plain variable when it needs it, after the other operand ran.
        if ($e->left instanceof Expr\Variable && !$e->right instanceof Expr\Variable && !$e->right instanceof Scalar) {
            $right = $this->eval($e->right, $s);
            return $this->operate($e->getOperatorSigil(), $this->eval($e->left, $s), $right);
        }
        $left = $this->eval($e->left, $s);
        $right = $this->eval($e->right, $s);
        if ($s->isConstant) {
            $s->line = $e->getStartLine();
        }
        $operator = $e->getOperatorSigil();
        if (($this->isCommandLine || $this->hosts !== null) && in_array($operator, ['*', '|', '&', '^'], true) && !(is_int($left) && is_int($right)) && self::rank($e->left) < self::rank($e->right)) {
            // PHP looks at a constant last, and at what was just worked out before what a call gave, so its complaints have them the other way round.
            [$left, $right] = [$right, $left];
        }
        if (($left instanceof Obj || $right instanceof Obj) && ($operator === '==' || $operator === '!=')) {
            // PHP makes a cast of a comparison with true or false that is written there. A number would otherwise take it for 1 or 0.
            [$object, $written] = $left instanceof Obj ? [$left, $e->right] : [$right, $e->left];
            if ($written instanceof Expr\ConstFetch && in_array($written->name->toLowerString(), ['true', 'false'], true)) {
                return ($this->isTruthy($object) === ($written->name->toLowerString() === 'true')) === ($operator === '==');
            }
        }
        return $this->operate($operator, $left, $right);
    }

    /** Where PHP keeps an operand: it puts the higher one first when the order makes no difference to the result. */
    private static function rank(Expr $e): int
    {
        return match (true) {
            self::isConstant($e) => 1,
            $e instanceof Expr\Variable => 8,
            $e instanceof Expr\CallLike && PHP_VERSION_ID < 80600 => 4, // since 8.6 it keeps the result of a call where it keeps all others
            default => 2,
        };
    }

    private static function isConstant(Expr $e): bool
    {
        // STDIN and the like are only there when a program runs, and not yet when it is compiled.
        return ($e instanceof Expr\UnaryMinus && $e->expr instanceof Scalar) || $e instanceof Scalar || $e instanceof Expr\Array_ || ($e instanceof Expr\ConstFetch && !in_array($e->name->toString(), ['STDIN', 'STDOUT', 'STDERR'], true));
    }

    private function evalOther(Expr $e, Scope $s): mixed
    {
        switch ($e::class) {
            case Expr\Variable::class:
                if (is_string($e->name)) {
                    if (array_key_exists($e->name, $s->vars)) {
                        return $s->vars[$e->name];
                    }
                    if ($e->name === 'this') {
                        return $s->object ?? throw $this->error('Error', 'Using $this when not in object context');
                    }
                    if ($this->program->isWhole && isset(self::SUPERGLOBALS[$e->name])) {
                        return $this->superglobal($e->name);
                    }
                    if ($this->isCommandLine && isset(self::SUPERGLOBALS[$e->name])) {
                        $this->bringGlobal($e->name);
                        if (array_key_exists($e->name, $this->globals->vars ?? [])) {
                            return $this->globals->vars[$e->name];
                        }
                        $this->warn("Undefined global variable \${$e->name}");
                        return null;
                    }
                    if ($e->name === '_ENV' || $e->name === '_SERVER') {
                        return $this->natives->readEnvironment();
                    }
                    if ($e->name === 'GLOBALS' && $this->globals !== null) {
                        return $this->globals->vars;
                    }
                    if (in_array($e->name, ['GLOBALS', '_GET', '_POST', '_SESSION', '_COOKIE', '_FILES', '_REQUEST'], true)) {
                        throw $this->unsupported("\${$e->name} is not modelled");
                    }
                    $this->warn("Undefined variable \${$e->name}");
                    return null;
                }
                return $this->eval(new Expr\Variable($this->variableName($e, $s), $e->getAttributes()), $s);
            case Scalar\Int_::class:
            case Scalar\String_::class:
            case Scalar\Float_::class:
            case Node\InterpolatedStringPart::class:
            case Literal::class:
                return $e->value;
            case Expr\PropertyFetch::class:
            case Expr\ArrayDimFetch::class:
            case Expr\MethodCall::class:
            case Expr\NullsafePropertyFetch::class:
            case Expr\NullsafeMethodCall::class:
                return $this->evalChain($e, $s);
            case Expr\Assign::class:
                if (self::bindsParts($e->var) && (self::isPlace($e->expr) || ($this->isCommandLine && self::isCall($e->expr)))) {
                    $isReal = true;
                    if (self::isPlace($e->expr)) {
                        $source = &$this->ref($e->expr, $s);
                    } else {
                        $source = &$this->refCall($e->expr, $s, null, $isReal);
                    }
                    foreach ($isReal ? [] : $e->var->items as $item) {
                        if ($item !== null && ($item->byRef || self::bindsParts($item->value))) {
                            $this->warn('Attempting to set reference to non referenceable value', E_NOTICE);
                        }
                    }
                    $this->bindParts($e->var, $source, $s);
                    return $source;
                }
                $target = $this->aim($e->var, $e->expr, $s, 'write');
                $value = $this->eval($e->expr, $s);
                return $this->assign($target, $value, $s);
            case Expr\StaticCall::class:
                return !$e->class instanceof Node\Name && self::isChain($e->class) ? $this->evalChain($e, $s) : $this->staticCall($e, $s);
            case Expr\FuncCall::class:
                return $this->functionCall($e, $s);
            case Expr\New_::class:
                if ($e->class instanceof Stmt\Class_) {
                    [$name, $class] = $this->program->nameAnonymous($e->class, $s->function->file);
                    $class ??= $this->linker?->declare($name, $e->class, $s->function->file) ?? $this->program->addAnonymous($e->class, $s->function->file);
                } else {
                    $class = $this->resolve($e->class, $s);
                }
                if (isset($this->givenClasses[$class->name]) && str_starts_with($s->function->file, $this->givenClasses[$class->name][0])) {
                    return $this->makeStandIn($e, $class, $s);
                }
                $constructor = $class->getMethod('__construct');
                if ($this->isCommandLine && $e->args !== [] && !$class->isAbstract()) {
                    // PHP makes the object before it looks at the arguments, and that shows in its number.
                    $s->line = $e->class->getStartLine();
                    return $this->instantiate($class, fn () => $constructor === null ? $this->rejectNames($this->args($e->args, null, $s)) : $this->args($e->args, $constructor, $s), $s);
                }
                $args = $this->args($e->args, $constructor, $s);
                $s->line = $this->isCommandLine ? $e->class->getStartLine() : $e->getStartLine();
                return $this->instantiate($class, $args, $s);
            case Expr\BinaryOp\BooleanAnd::class:
            case Expr\BinaryOp\LogicalAnd::class:
                return $this->isTrue($e->left, $s) && $this->isTrue($e->right, $s);
            case Expr\BinaryOp\BooleanOr::class:
            case Expr\BinaryOp\LogicalOr::class:
                return $this->isTrue($e->left, $s) || $this->isTrue($e->right, $s);
            case Expr\BinaryOp\Pipe::class:
                $value = $this->eval($e->left, $s);
                $callee = $this->eval($e->right, $s);
                if ($callee instanceof Lambda && $e->right instanceof Expr\CallLike && $e->right->isFirstClassCallable()) {
                    $callee->dropNumber(); // PHP calls the function itself
                }
                $lambda = $this->toLambda($callee, $why) ?? $this->refuseMissing($callee) ?? throw $this->error('Error', is_string($callee) && !str_contains($callee, '::') ? "Call to undefined function {$callee}()" : ($callee instanceof Obj ? "Object of type {$callee->class} is not callable" : (is_array($callee) || is_string($callee) ? (string) $why : 'Value of type ' . Types::nameOf($callee) . ' is not callable')));
                if (!$callee instanceof Obj) {
                    $lambda->dropNumber();
                }
                if ($this->isReference(0, $lambda->native === null ? $lambda->function : null, $lambda->native) && ($lambda->native === null || !$this->natives->prefersReference($lambda->native))) {
                    throw $this->error('Error', $this->describeParameter(0, $lambda->native === null ? $lambda->function : null, $lambda->native)[0] . '(): Argument #1 ($' . $this->describeParameter(0, $lambda->native === null ? $lambda->function : null, $lambda->native)[2] . ') could not be passed by reference');
                }
                return $lambda->native !== null && is_string($callee) && $this->isCommandLine ? $this->callNative($lambda->native, [$value], $s->function->isStrict) : $this->callLambda($lambda, [$value]);
            case Expr\BinaryOp\Coalesce::class:
                return $this->quiet($e->left, $s) ?? $this->eval($e->right, $s);
            case Expr\BooleanNot::class:
                return !$this->isTrue($e->expr, $s);
            case Expr\Ternary::class:
                if ($e->if === null) {
                    $value = $this->eval($e->cond, $s);
                    return $this->isTruthy($value) ? $value : $this->eval($e->else, $s);
                }
                return $this->isTrue($e->cond, $s) ? $this->eval($e->if, $s) : $this->eval($e->else, $s);
            case Expr\Array_::class:
                try {
                    return $this->arrayLiteral($e, $s);
                } catch (\Error $error) {
                    throw $this->translate($error);
                }
            case Expr\ConstFetch::class:
                if ($s->isConstant) {
                    $s->line = $e->getStartLine();
                }
                return $this->constantFetch($e);
            case Expr\ClassConstFetch::class:
                return self::isChain($e->class) ? $this->evalChain($e, $s) : $this->classConstantFetch($e, $s);
            case Scalar\InterpolatedString::class:
                $text = '';
                foreach ($e->parts as $part) {
                    $text .= $part instanceof Node\InterpolatedStringPart ? $part->value : $this->toString($this->eval($part, $s));
                }
                return $text;
            case Expr\Closure::class:
            case Expr\ArrowFunction::class:
                return $this->closure($e, $s);
            case Expr\Match_::class:
                return $this->match($e, $s);
            case Expr\Instanceof_::class:
                $value = $this->eval($e->expr, $s);
                if ($e->class instanceof Node\Name && !in_array($e->class->toLowerString(), ['self', 'static', 'parent'], true)) {
                    return $value instanceof Obj && $this->isInstance($value, $e->class->toString());
                }
                if ($e->class instanceof Expr) {
                    $class = $this->eval($e->class, $s);
                    return $value instanceof Obj && $this->isInstance($value, $class instanceof Obj ? $class->class : (string) $class);
                }
                return $value instanceof Obj && $this->isInstance($value, $this->resolve($e->class, $s)->name);
            case Expr\StaticPropertyFetch::class:
                if (!$e->class instanceof Node\Name && self::isChain($e->class)) {
                    return $this->evalChain($e, $s);
                }
                [$class, $name] = $this->locateStatic($e, $s);
                return array_key_exists($name, $this->statics[$class->name])
                    ? $this->statics[$class->name][$name]
                    : throw $this->error('Error', "Typed static property {$class->name}::\${$name} must not be accessed before initialization");
            case Expr\PreInc::class:
            case Expr\PreDec::class:
            case Expr\PostInc::class:
            case Expr\PostDec::class:
                return $this->step($e, $s);
            case Expr\Cast\Void_::class:
                $this->eval($e->expr, $s);
                return null;
            case Expr\Cast\Int_::class:
            case Expr\Cast\Double::class:
            case Expr\Cast\String_::class:
            case Expr\Cast\Bool_::class:
            case Expr\Cast\Array_::class:
            case Expr\Cast\Object_::class:
                return $this->cast($e, $this->eval($e->expr, $s), $s);
            case Expr\Isset_::class:
                return self::all($e->vars, fn (Expr $var) => $this->isSet($var, $s));
            case Expr\Empty_::class:
                if ($e->expr instanceof Expr\PropertyFetch || $e->expr instanceof Expr\NullsafePropertyFetch) {
                    $object = $this->quiet($e->expr->var, $s);
                    if ($object instanceof Obj && HostObjects::isNumber($object)) {
                        return HostObjects::isEmpty($object, $this->memberName($e->expr->name, $s));
                    }
                    if ($this->isXml($object)) {
                        return $this->callMethod($object, 'isEmpty_', ['empty', $this->memberName($e->expr->name, $s)]);
                    }
                    return !$object instanceof Obj || !$this->isTruthy($this->quietProperty($object, $this->memberName($e->expr->name, $s), $s, true));
                }
                if ($e->expr instanceof Expr\ArrayDimFetch && $e->expr->dim !== null) {
                    $owner = $this->quietOwner($e->expr->var, $s);
                    if ($this->isXml($owner)) {
                        return $this->callMethod($owner, 'isEmpty_', ['empty_item', $this->eval($e->expr->dim, $s)]);
                    }
                    return !$this->isTruthy($this->quietItem($owner, $e->expr, $s, true));
                }
                return !$this->isTruthy($this->quiet($e->expr, $s));
            case Expr\Throw_::class:
                $value = $this->eval($e->expr, $s);
                throw $value instanceof Obj && $this->isInstance($value, 'Throwable') ? new Thrown($value) : $this->error('Error', $value instanceof Obj ? 'Cannot throw objects that do not implement Throwable' : 'Can only throw objects');
            case Expr\Clone_::class:
                return $this->clone($this->eval($e->expr, $s));
            case Expr\UnaryMinus::class:
            case Expr\UnaryPlus::class:
            case Expr\BitwiseNot::class:
                $value = $this->eval($e->expr, $s);
                if ($value instanceof Obj) {
                    return $e instanceof Expr\BitwiseNot ? throw $this->error('TypeError', 'Cannot perform bitwise not on ' . Types::nameOf($value)) : $this->operate('*', $value, $e instanceof Expr\UnaryMinus ? -1 : 1);
                }
                try {
                    return $e instanceof Expr\UnaryMinus ? -$value : ($e instanceof Expr\UnaryPlus ? +$value : ~$value);
                } catch (\Error $error) {
                    throw $this->translate($error);
                }
            case Expr\AssignRef::class:
                return $this->assignReference($e, $s);
            case Expr\AssignOp\Coalesce::class:
                $memo = ' memo' . spl_object_id($e);
                $target = $this->freeze($this->isCommandLine ? $this->remindCall($e->var, $memo, $s) : $e->var, $s);
                $value = $this->quiet($target, $s) ?? $this->assign($target, $this->eval($e->expr, $s), $s);
                unset($s->vars[$memo]);
                return $value;
            case Expr\ErrorSuppress::class:
                $this->silence++;
                $reporting = $this->reporting;
                if ($this->isCommandLine) {
                    $this->reporting &= self::FATAL;
                }
                try {
                    return $this->eval($e->expr, $s);
                } finally {
                    $this->silence--;
                    // What the program itself has set meanwhile stays.
                    if (($this->reporting & ~self::FATAL) === 0) {
                        $this->reporting = $reporting;
                    }
                }
            case Expr\Yield_::class:
                $key = $e->key === null ? null : $this->eval($e->key, $s);
                if ($e->value !== null && $s->generator?->byRef === true) {
                    $value = &$this->refYielded($e->value, $s);
                } else {
                    $value = $e->value === null ? null : $this->eval($e->value, $s);
                }
                return $this->yield($key, $value, $e->key !== null, $s);
            case Expr\YieldFrom::class:
                return $this->yieldFrom($this->eval($e->expr, $s), $s);
            case Expr\Include_::class:
                return $this->evalInclude($e, $s);
            case Expr\Eval_::class:
                $code = $this->toString($this->eval($e->expr, $s));
                if ($this->isCommandLine) {
                    // The line is that of the text, which in a heredoc starts on the next one.
                    $s->line = $e->expr->getStartLine() + (in_array($e->expr->getAttribute('kind'), [Scalar\String_::KIND_HEREDOC, Scalar\String_::KIND_NOWDOC], true) ? 1 : 0);
                }
                try {
                    $file = $this->program->addText("{$s->function->file}({$s->line}) : eval()'d code", "<?php {$code}");
                } catch (PhpSourceError $error) {
                    $found = Lint::findSyntaxError("<?php {$code}");
                    if ($found !== null) {
                        $object = $this->instantiate($this->need('ParseError'), [$found[0]]);
                        [$object->props['file'], $object->props['line']] = [$s->function->file . "({$s->line}) : eval()'d code", $found[1]];
                        throw new Thrown($object);
                    }
                    foreach ($this->compiler === null ? [] : ($this->compiler)("<?php {$code}") as [$kind, $message, $line]) {
                        if ($kind === 'Fatal error') {
                            $this->show(E_COMPILE_ERROR, $message, "{$s->function->file}({$s->line}) : eval()'d code", $line);
                            throw new Exited(255, true);
                        }
                    }
                    throw $this->error('ParseError', (string) preg_replace("/^.*eval\\(\\)'d code#\\w+:\\d+: /", '', $error->getMessage()));
                }
                return $this->includeFile($file, $s, false, 'eval');
            case Expr\Print_::class:
                $this->output .= $this->toString($this->eval($e->expr, $s));
                $this->bufferer->hasSizes && $this->bufferer->overflow();
                return 1;
            case Expr\Exit_::class:
                $value = $e->expr === null ? 0 : $this->eval($e->expr, $s);
                if ($this->isCommandLine && PHP_VERSION_ID >= 80400) {
                    $s->line = $e->getStartLine();
                    return $this->natives->call('exit', [$value], $s->function->isStrict);
                }
                if (!is_int($value)) {
                    $this->output .= $this->toString($value);
                }
                throw new Exited(is_int($value) ? $value : 0);
            case Scalar\MagicConst\Class_::class:
                return $s->class->name ?? '';
            case Scalar\MagicConst\Method::class:
                return $s->function->getMethodName();
            case Scalar\MagicConst\Property::class:
                return $e->getAttribute('property') ?? (preg_match('/^\$(\w+)::/', $s->function->name, $match) === 1 ? $match[1] : '');
            case Scalar\MagicConst\Function_::class:
                return $s->function->getWrittenName();
            case Scalar\MagicConst\Line::class:
                return $e->getStartLine();
            case Scalar\MagicConst\File::class:
                return self::showFile($s->function->file);
            case Scalar\MagicConst\Namespace_::class:
                return $e->getAttribute('namespace') ?? '';
            case Scalar\MagicConst\Trait_::class:
                return $e->getAttribute('trait') ?? '';
            case Scalar\MagicConst\Dir::class:
                return dirname($s->function->file);
        }
        if ($e instanceof Expr\BinaryOp) {
            return $this->evalBinary($e, $s);
        }
        if ($e instanceof Expr\AssignOp) {
            return $this->assignOperation($e, $s);
        }
        throw $this->unsupported('`' . str_replace(['PhpParser\\Node\\', 'Expr\\', '_'], '', $e::class) . '` is not supported');
    }

    /**
     * The element that a step or a compound assignment changes, looked up once: what is on the way to it is made first, and PHP says what was not there.
     *
     * @param 'operator'|'step' $use
     */
    private function holdElement(Expr\ArrayDimFetch $target, Scope $s, string $use): Expr
    {
        $base = &$this->refStep($target->var, $s);
        $key = $target->dim === null ? null : $this->eval($target->dim, $s);
        if ($base instanceof Obj && $use === 'operator') {
            if ($target->dim === null && $this->isPlainArray($base)) {
                $s->vars[' place'] = &$this->itemOf($base, null, false, true);
                return new Expr\Variable(' place', $target->getAttributes());
            }
            if ($target->dim === null) {
                $this->refuseBare($base);
            }
            return new Expr\ArrayDimFetch(new Literal($base, []), new Literal($key, []), $target->getAttributes());
        }
        if (is_array($base) && $target->var instanceof Expr\Variable && $target->var->name === 'GLOBALS' && is_string($key) && !array_key_exists($key, $base)) {
            $this->warn("Undefined global variable \${$key}");
            $base[$key] ??= null;
        }
        $place = &$this->refElement($base, $key, $target->dim !== null, false, $use, true);
        $s->vars[' place'] = &$place;
        return new Expr\Variable(' place', $target->getAttributes());
    }

    /** The key of an array that a value becomes, with all that PHP says about it. */
    private function arrayKey(mixed $key): int|string
    {
        return array_key_first([$this->toKey($key) => null]);
    }

    /** The key that isset() asks for: where two methods of PHP's own get it here, it is converted once. */
    private function askedKey(Obj $base, mixed $key): mixed
    {
        $isPlain = $this->isCommandLine && !is_int($key) && !is_string($key) && !$key instanceof Obj && !is_array($key) && $this->isPlainArray($base) && $this->classOf($base)->getMethod('offsetExists')?->class?->isStub === true;
        return $isPlain ? $this->arrayKey($key) : $key;
    }

    /** Says what PHP says when a part of a character of a string is unset. */
    private function refuseTextUnset(mixed $key): void
    {
        $key = $this->toKey($key, 'on string');
        $text = 'text';
        try {
            unset($text[$key][0]);
        } catch (\Error $error) {
            throw $this->translate($error);
        }
    }

    /** Whether the elements of an object are those of an array of PHP's own. */
    private function isPlainArray(Obj $object): bool
    {
        $getter = $this->classOf($object)->getMethod('offsetGet');
        return $getter?->class?->isStub === true && ($getter->class->isA('ArrayObject') || $getter->class->isA('ArrayIterator'));
    }

    /** Stops where an offsetGet() of the program would be called for `[]` by one of PHP's own classes. */
    private function refuseBare(Obj $object, bool $isNested = false): void
    {
        $class = $this->classOf($object);
        $getter = $class->getMethod('offsetGet');
        if ($class->name === 'WeakMap') {
            throw $this->error('Error', 'Cannot append to WeakMap');
        }
        if ($class->isA('SplFixedArray') && $getter?->class?->isStub === true) {
            throw $this->error('Error', '[] operator not supported for SplFixedArray');
        }
        if ($getter?->class?->isStub === false && ($class->isA('ArrayObject') || $class->isA('ArrayIterator'))) {
            [$name, $number, $parameter] = $this->describeParameter(0, $getter, null);
            // PHP says it after the error, and calls no handler of the program while there is one.
            $isNested && array_filter($this->errorHandlers) === [] && $this->warn("Indirect modification of overloaded element of {$this->showClass($class->name)} has no effect", E_NOTICE);
            throw $this->error('ArgumentCountError', "{$name}(): Argument #{$number} (\${$parameter}) not passed");
        }
    }

    private function holdObject(Expr\PropertyFetch $target, Scope $s): Expr\PropertyFetch
    {
        return new Expr\PropertyFetch(new Literal($this->evalOwner($target->var, $s, 'step'), $target->getAttributes()), $target->name, $target->getAttributes());
    }

    private function &refStep(Expr $e, Scope $s, string $use = 'array'): mixed
    {
        if ($e instanceof Expr\Variable && is_string($e->name) && !in_array($e->name, ['this', 'GLOBALS'], true) && !isset(self::SUPERGLOBALS[$e->name]) && !array_key_exists($e->name, $s->vars)) {
            $this->warn("Undefined variable \${$e->name}");
            $s->vars[$e->name] = null;
        }
        if ($e instanceof Expr\ArrayDimFetch) {
            $base = &$this->refStep($e->var, $s);
            $key = $e->dim === null ? null : $this->eval($e->dim, $s);
            return $this->refElement($base, $key, $e->dim !== null, false, $use, true);
        }
        if ($e instanceof Expr\PropertyFetch) {
            $object = $this->evalOwner($e->var, $s, 'step');
            if ($object instanceof Obj) {
                $name = $this->memberName($e->name, $s);
                $this->makeProperty($object, $name, $s);
                [$def, $key] = $this->locate($this->classOf($object), $name, $s->class);
                if ($def?->type !== null && !$def->isReadonly && $def->hooks === [] && $object->lazy === null && !isset($object->gone[$name]) && $this->canSee($def->visibility, $def, $s->class) && $this->canSee($def->writeVisibility, $def, $s->class)) {
                    if (!array_key_exists($key, $object->props)) {
                        throw $this->error('Error', "Typed property {$def->class->name}::\${$name} must not be accessed before initialization");
                    }
                    return $object->props[$key]; // PHP does not ask here whether the type allows an array
                }
                return $this->refProperty($object, $name, $s);
            }
        }
        return $this->ref($e, $s);
    }

    /** A readonly property that has a value takes no step, whatever is in it. */
    private function refuseStep(Expr\PropertyFetch $target, Scope $s): void
    {
        $object = $this->eval($target->var, $s);
        if (!$object instanceof Obj) {
            throw $this->error('Error', "Attempt to increment/decrement property \"{$this->memberName($target->name, $s)}\" on " . Types::nameOf($object));
        }
        if ($object->lazy !== null) {
            return;
        }
        $name = $this->memberName($target->name, $s);
        if ($this->makeProperty($object, $name, $s)) {
            return;
        }
        [$def, $key] = $this->locate($this->classOf($object), $name, $s->class);
        if ($def?->isReadonly === true && ($object->props[$key] ?? null) instanceof Obj && $this->canSee($def->visibility, $def, $s->class) && !isset($this->cloning[spl_object_id($object)][$name])) {
            throw $this->error('Error', "Cannot modify readonly property {$def->class->name}::\${$name}");
        }
    }

    /**
     * The object whose property is written: one that is to be found in a property without a value is not read, but written too.
     */
    private function evalOwner(Expr $e, Scope $s, string $how = 'write'): mixed
    {
        if ($this->isCommandLine && $e instanceof Expr\PropertyFetch) {
            $object = $how === 'unset' && $e->var instanceof Expr\Variable ? $this->eval($e->var, $s) : $this->evalOwner($e->var, $s, $how);
            $name = $this->memberName($e->name, $s);
            if ($object instanceof Obj) {
                if ($this->makeProperty($object, $name, $s, $how === 'step')) {
                    return null;
                }
                [$def, $key] = $this->locate($this->classOf($object), $name, $s->class);
                if ($how !== 'step' && $def?->type !== null && !$def->isStatic && $def->hooks === [] && $object->lazy === null && $object->instance === null && !array_key_exists($key, $object->props) && !isset($object->gone[$name]) && $this->canSee($def->visibility, $def, $s->class)) {
                    return $def->isReadonly && $how !== 'unset' ? throw $this->error('Error', "Cannot indirectly modify readonly property {$def->class->name}::\${$name}") : ($how === 'unset' || $this->canSee($def->writeVisibility, $def, $s->class) ? null : throw $this->error('Error', "Cannot indirectly modify {$def->writeVisibility}(set) property {$def->class->name}::\${$name} from " . $this->describeScope($s)));
                }
                if ($how !== 'unset' && $def === null && !$object->isBag && $object->lazy === null && !array_key_exists($key, $object->props) && $this->classOf($object)->getMethod('__get') !== null) {
                    return $this->refProperty($object, $name, $s);
                }
                return $this->getProperty($object, $name, $s);
            }
            return $how === 'unset' ? null : throw $this->error('Error', "Attempt to modify property \"{$name}\" on " . Types::nameOf($object));
        }
        if ($this->isCommandLine && $how !== 'step' && $e instanceof Expr\Variable && is_string($e->name) && $e->name !== 'this' && $e->name !== 'GLOBALS' && !isset(self::SUPERGLOBALS[$e->name])) {
            return $s->vars[$e->name] ?? null;
        }
        if ($this->isCommandLine && $how !== 'unset' && $e instanceof Expr\ArrayDimFetch) {
            return $how === 'step' ? $this->refStep($e, $s, 'object') : $this->ref($e, $s, false, 'object');
        }
        if ($how === 'unset' && $e instanceof Expr\StaticPropertyFetch) {
            return $this->quiet($e, $s);
        }
        return $how === 'unset' && $e instanceof Expr\ArrayDimFetch && $this->quiet($e->var, $s) === null ? null : $this->eval($e, $s);
    }

    /** The property that holds the reference in this place, if any, and that cannot hold a float, or an array. */
    private function findHeld(Expr $target, Scope $s, bool $isArray): ?PropertyDef
    {
        if (!self::isPlace($target) || $this->held === null) {
            return null;
        }
        $place = [];
        if ($target instanceof Expr\PropertyFetch) {
            $object = $this->eval($target->var, $s);
            [, $key] = $object instanceof Obj ? $this->locate($this->classOf($object), $this->memberName($target->name, $s), $s->class) : [null, ''];
            if (!$object instanceof Obj || !array_key_exists($key, $object->props)) {
                return null;
            }
            $place[0] = &$object->props[$key];
        } else {
            $place[0] = &$this->ref($target, $s);
        }
        return $isArray ? $this->held->findArrayLimit($place, 0) : $this->held->findLimit($place, 0);
    }

    /** A property that holds no float cannot go past the last integer. */
    private function checkStep(Expr\PropertyFetch|Expr\StaticPropertyFetch $target, bool $isUp, Scope $s): void
    {
        $object = $target instanceof Expr\PropertyFetch ? $this->eval($target->var, $s) : null;
        $name = $target instanceof Expr\PropertyFetch ? $this->memberName($target->name, $s) : $target->name->name ?? '';
        $class = $object instanceof Obj ? $this->classOf($object) : ($target instanceof Expr\StaticPropertyFetch ? $this->resolve($target->class, $s) : null);
        $def = $class?->properties[$name] ?? null;
        if ($def?->type !== null && !$this->types->convert($def->type, 1.5, true, $def->class, $class)[0]) {
            throw $this->error('TypeError', 'Cannot ' . ($isUp ? 'in' : 'de') . "crement property {$this->showClass($def->class->name)}::\${$name} of type " . Types::writeOf($def) . ' past its ' . ($isUp ? 'maximal' : 'minimal') . ' value');
        }
    }

    private static function getOperator(Expr\AssignOp $e): string
    {
        return match ($e::class) {
            Expr\AssignOp\Plus::class => '+',
            Expr\AssignOp\Minus::class => '-',
            Expr\AssignOp\Mul::class => '*',
            Expr\AssignOp\Div::class => '/',
            Expr\AssignOp\Mod::class => '%',
            Expr\AssignOp\Pow::class => '**',
            Expr\AssignOp\Concat::class => '.',
            Expr\AssignOp\BitwiseAnd::class => '&',
            Expr\AssignOp\BitwiseOr::class => '|',
            Expr\AssignOp\BitwiseXor::class => '^',
            Expr\AssignOp\ShiftLeft::class => '<<',
            Expr\AssignOp\ShiftRight::class => '>>',
            default => throw new \LogicException($e::class),
        };
    }

    /** A step of a chain such as `$a?->b['c']->d()`: null ends the whole chain. */
    private function link(Expr $e, Scope $s): mixed
    {
        switch ($e::class) {
            case Expr\PropertyFetch::class:
            case Expr\NullsafePropertyFetch::class:
                if ($e->var instanceof Expr\PropertyFetch && $e->name instanceof Expr && !$e->name instanceof Expr\Variable && $this->isCommandLine) {
                    $e = $this->nameFirst($e, $s);
                }
                $object = $this->link($e->var, $s);
                if ($this->isShort) {
                    return null;
                }
                if ($object === null && $e instanceof Expr\NullsafePropertyFetch) {
                    $this->isShort = true;
                    return null;
                }
                $name = $e->name instanceof Node\Identifier ? $e->name->name : $this->memberName($e->name, $s);
                if ($object instanceof Obj) {
                    if (($s->isInitial || $s->isConstant) && $this->isCommandLine && !$this->classOf($object)->isEnum()) {
                        throw $this->error('Error', 'Fetching properties on non-enums in constant expressions is not allowed');
                    }
                    return $this->getProperty($object, $name, $s);
                }
                $this->warn("Attempt to read property \"{$name}\" on " . ($this->isCommandLine ? Types::nameOf($object) : get_debug_type($object)));
                return null;
            case Expr\ArrayDimFetch::class:
                $base = $this->link($e->var, $s);
                if ($this->isShort) {
                    return null;
                }
                if ($e->dim === null) {
                    throw $this->error('Error', 'Cannot use [] for reading');
                }
                $key = $this->eval($e->dim, $s);
                if ($base instanceof Obj && $s->isConstant) {
                    throw $this->error('Error', 'Cannot use [] on objects in constant expression');
                }
                if ($base instanceof Obj) {
                    return $this->isInstance($base, 'ArrayAccess')
                        ? $this->callMethod($base, 'offsetGet', [$key])
                        : throw $this->error('Error', "Cannot use object of type {$base->class} as array");
                }
                if (is_array($base)) {
                    if ($e->var instanceof Expr\Variable && $e->var->name === 'GLOBALS' && $this->isCommandLine && !array_key_exists($this->toString($key), $base)) {
                        $this->warn('Undefined global variable $' . $this->toString($key));
                        return null;
                    }
                    return $base[$this->toKey($key)];
                }
                try {
                    return $base[is_string($base) ? $this->toKey($key, 'on string') : $key];
                } catch (\Error $error) {
                    throw $this->translate($error);
                }
            case Expr\MethodCall::class:
            case Expr\NullsafeMethodCall::class:
                return $this->methodCall($e, $s);
            case Expr\StaticPropertyFetch::class:
            case Expr\StaticCall::class:
            case Expr\ClassConstFetch::class:
                if (self::isChain($e->class)) {
                    $class = $this->link($e->class, $s);
                    if ($this->isShort) {
                        return null;
                    }
                    $e = clone $e;
                    $e->class = new Literal($class, $e->getAttributes());
                }
        }
        return $this->eval($e, $s);
    }

    /** Works out the names of the properties of a chain, which PHP does before it reads the first one. */
    private function nameFirst(Expr\PropertyFetch|Expr\NullsafePropertyFetch $e, Scope $s): Expr\PropertyFetch|Expr\NullsafePropertyFetch
    {
        $var = $e->var instanceof Expr\PropertyFetch ? $this->nameFirst($e->var, $s) : $e->var;
        $name = $e->name instanceof Expr && !$e->name instanceof Expr\Variable ? new Literal($this->memberName($e->name, $s), $e->name->getAttributes()) : $e->name;
        $named = clone $e;
        [$named->var, $named->name] = [$var, $name];
        return $named;
    }

    private function evalChain(Expr $e, Scope $s): mixed
    {
        $saved = $this->isShort;
        $this->isShort = false;
        $value = $this->link($e, $s);
        $this->isShort = $saved;
        return $value;
    }

    private static function isChain(Node $e): bool
    {
        return $e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch || $e instanceof Expr\ArrayDimFetch || $e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall || (($e instanceof Expr\StaticPropertyFetch || $e instanceof Expr\StaticCall || $e instanceof Expr\ClassConstFetch) && self::isChain($e->class));
    }

    /** @param string $where what an error says after the type of the key */
    public function toKey(mixed $key, string $where = 'on array', string $verb = 'access'): mixed
    {
        if (!is_scalar($key) && $this->isCommandLine && self::isResource($key)) {
            if ($where === 'on string') {
                throw $this->error('TypeError', 'Cannot access offset of type resource on string');
            }
            $number = $this->resourceNumber($key);
            $this->warn("Resource ID#{$number} used as offset, casting to integer ({$number})");
            return $number;
        }
        return $key instanceof Obj || is_array($key) ? throw $this->error('TypeError', "Cannot {$verb} offset of type " . ($key instanceof Obj ? $this->showClass($key->class) : 'array') . " {$where}") : $key;
    }

    private function isSet(Expr $e, Scope $s): bool
    {
        if ($e instanceof Expr\Variable && $e->name === 'this') {
            return $s->object !== null;
        }
        if ($e instanceof Expr\ArrayDimFetch && $e->dim !== null) {
            $base = $this->quietOwner($e->var, $s);
            if ($base instanceof Obj) {
                $key = $this->eval($e->dim, $s);
                if (!$this->isInstance($base, 'ArrayAccess')) {
                    throw $this->error('Error', "Cannot use object of type {$base->class} as array");
                }
                $key = $this->askedKey($base, $key);
                if (!$this->isTruthy($this->callMethod($base, 'offsetExists', [$key]))) {
                    return false;
                }
                $exists = $this->classOf($base)->getMethod('offsetExists');
                // These two say that a null exists, and isset() still says no. They look at it themselves.
                return $exists?->class?->isStub !== true || !($exists->class->isA('ArrayObject') || $exists->class->isA('ArrayIterator')) || $this->call($exists->class->getMethod('offsetGet'), [$key], $base, $exists->class) !== null;
            }
            return $this->quietItem($base, $e, $s, true) !== null;
        }
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
            $base = $this->quietOwner($e->var, $s);
            if ($base instanceof Obj) {
                $name = $this->memberName($e->name, $s);
                if ($base->isBag && !$this->hasOwn($base, $name, $s)) {
                    return $this->quietProperty($base, $name, $s) !== null;
                }
                if ($this->hosts?->owns($base, $name) === true) {
                    return $this->hosts->has($base, $name);
                }
                if ($base->lazy !== null || $base->instance !== null) {
                    return $this->isSetLazily($base, $name, $s);
                }
                $class = $this->classOf($base);
                [$def, $key] = $this->locate($class, $name, $s->class);
                if ($def === null ? !array_key_exists($key, $base->props) : !$this->canSee($def->visibility, $def, $s->class) || isset($base->gone[$name])) {
                    return $this->hasMagic($base, $name);
                }
                return $this->quietProperty($base, $name, $s) !== null;
            }
            $this->evalUnusedName($e, $base, $s);
            return false;
        }
        return $this->quiet($e, $s) !== null;
    }

    /** isset() of a property of a lazy object. */
    private function isSetLazily(Obj $object, string $name, Scope $s): bool
    {
        if ($object->lazy !== null && !$this->isAnswered($object, $name, $s, '__isset', 'get')) {
            $this->wake($object, $name);
        }
        if ($object->instance !== null && ($instance = $this->behind($object, $name, $s, 'isset', 'get')) !== null) {
            return $this->passOn($object, $instance, $name, 'isset', fn (Obj $instance) => $this->isSetLazily($instance, $name, $s));
        }
        [$def, $key] = $this->locate($this->classOf($object), $name, $s->class);
        if ($def === null ? !array_key_exists($key, $object->props) : !$this->canSee($def->visibility, $def, $s->class) || isset($object->gone[$name])) {
            return $this->hasMagic($object, $name);
        }
        return $this->quietProperty($object, $name, $s) !== null;
    }

    /** The value of an expression as `??` and isset() read it: null for what does not exist. */
    private function quiet(Expr $e, Scope $s): mixed
    {
        switch ($e::class) {
            case Expr\Variable::class:
                $name = is_string($e->name) ? $e->name : $this->variableName($e, $s);
                if ($this->isCommandLine && isset(self::SUPERGLOBALS[$name])) {
                    $this->bringGlobal($name);
                    return $this->globals->vars[$name] ?? null;
                }
                return $s->vars[$name] ?? ($name === 'this' ? $s->object : (in_array($name, ['GLOBALS', '_SERVER', '_ENV'], true) || ($this->program->isWhole && isset(self::SUPERGLOBALS[$name])) ? $this->eval($e, $s) : null));
            case Expr\ArrayDimFetch::class:
                return $this->quietItem($this->quietOwner($e->var, $s), $e, $s);
            case Expr\PropertyFetch::class:
            case Expr\NullsafePropertyFetch::class:
                $object = $this->quietOwner($e->var, $s);
                if (!$object instanceof Obj) {
                    $this->evalUnusedName($e, $object, $s);
                    return null;
                }
                return $this->quietProperty($object, $this->memberName($e->name, $s), $s);
            case Expr\StaticPropertyFetch::class:
                $class = $this->resolve($e->class, $s);
                $name = $e->name instanceof Node\VarLikeIdentifier ? $e->name->toString() : (string) $this->eval($e->name, $s);
                $def = $class->properties[$name] ?? null;
                if ($def === null ? $this->findStandIn($class) === null : !$def->isStatic || !$this->canSee($def->visibility, $def, $s->class)) {
                    return null;
                }
                [$class, $name] = $this->locateStatic(new Expr\StaticPropertyFetch(new Node\Name\FullyQualified($class->name), new Node\VarLikeIdentifier($name)), $s);
                return $this->statics[$class->name][$name] ?? null;
        }
        return $this->eval($e, $s);
    }

    /** What has the property or the element that quiet() reads. Only `$this` has to be there. */
    private function quietOwner(Expr $e, Scope $s): mixed
    {
        if ($e instanceof Expr\Variable && $e->name === 'this' && $s->object === null) {
            throw $this->error('Error', 'Using $this when not in object context');
        }
        return $this->quiet($e, $s);
    }

    /** The name of a property is evaluated even when nothing has it. */
    private function evalUnusedName(Expr\PropertyFetch|Expr\NullsafePropertyFetch $e, mixed $owner, Scope $s): void
    {
        if (!$e->name instanceof Node\Identifier && ($owner !== null || $e instanceof Expr\PropertyFetch) && !self::isShortened($e->var)) {
            $this->memberName($e->name, $s);
        }
    }

    /** Whether a `?->` on the way may have ended the chain. */
    private static function isShortened(Expr $e): bool
    {
        for (; self::isChain($e); $e = $e->var ?? $e->class) {
            if ($e instanceof Expr\NullsafePropertyFetch || $e instanceof Expr\NullsafeMethodCall) {
                return true;
            }
        }
        return false;
    }

    /** What quiet() gives for `$base[...]`. */
    private function quietItem(mixed $base, Expr\ArrayDimFetch $e, Scope $s, bool $isLast = false): mixed
    {
        if ($base === null || $e->dim === null) {
            if ($e->dim !== null && !$e->dim instanceof Scalar && !self::isShortened($e->var)) {
                $this->eval($e->dim, $s);
            }
            return null;
        }
        $key = $this->eval($e->dim, $s);
        if ($isLast && is_float($key) && is_array($base) && $this->isCommandLine && $e->var instanceof Expr\Variable) {
            $key = $this->arrayKey($key);
            if ($this->quiet($e->var, $s) === null) {
                return null; // the handler of the program took the array away
            }
        }
        if ($base instanceof Obj) {
            if (!$this->isInstance($base, 'ArrayAccess')) {
                throw $this->error('Error', "Cannot use object of type {$base->class} as array");
            }
            $key = $this->askedKey($base, $key);
            $exists = $this->classOf($base)->getMethod('offsetExists');
            if ($isLast && $this->isInstance($base, 'SplFixedArray')) {
                if ($exists?->class?->isStub !== true) {
                    return $this->isTruthy($this->callMethod($base, 'offsetExists', [$key]));
                }
                $index = $this->call($exists->class->getMethod('at_'), [$key], $base, $exists->class);
                return $this->isTruthy($this->call($exists, [$index], $base, $exists->class)) ? $this->call($exists->class->getMethod('offsetGet'), [$index], $base, $exists->class) : null;
            }
            if ($exists?->class?->isStub === true && ($exists->class->isA('ArrayObject') || $exists->class->isA('ArrayIterator'))) {
                $getter = $exists->class->getMethod('offsetGet');
                $isThere = $this->isTruthy($this->call($exists, [$key], $base, $exists->class)) && ($isLast || $this->call($getter, [$key], $base, $exists->class) !== null);
                return $isThere ? $this->callMethod($base, 'offsetGet', [$key]) : null;
            }
            return $this->isTruthy($this->callMethod($base, 'offsetExists', [$key])) ? $this->callMethod($base, 'offsetGet', [$key]) : null;
        }
        try {
            if ($isLast && is_string($base) && ($key instanceof Obj || is_array($key) || self::isResource($key) || !isset($base[$key]))) {
                return null;
            }
            return $base[is_array($base) || is_string($base) ? $this->toKey($key, $isLast || !$this->isCommandLine ? 'in isset or empty' : (is_array($base) ? 'on array' : 'on string')) : $key] ?? null;
        } catch (\Error $error) {
            throw $this->translate($error);
        }
    }

    /** What quiet() gives for `$object->name`, or empty(), which never asks __get() when __isset() did not say yes. */
    private function quietProperty(Obj $object, string $name, Scope $s, bool $isEmpty = false): mixed
    {
        if ($object->isBag && !$this->hasOwn($object, $name, $s)) {
            return $this->isTruthy($this->callMethod($object, 'offsetExists', [$name])) ? $this->callMethod($object, 'offsetGet', [$name]) : null;
        }
        if ($object->missing !== null || ($object->lazy !== null && !$this->isAnswered($object, $name, $s, '__isset', 'get') && ($isEmpty || !$this->isAnswered($object, $name, $s, '__get', 'get')))) {
            $this->wake($object, $name);
        }
        if ($this->hosts?->owns($object, $name) === true) {
            return $this->hosts->has($object, $name) ? $this->hosts->read($object, $name) : null;
        }
        $kind = $isEmpty || $this->classOf($object)->getMethod('__isset') !== null ? 'isset' : 'get';
        if ($object->instance !== null && ($instance = $this->behind($object, $name, $s, $kind, 'get')) !== null && ($isEmpty || $kind === 'get' || $this->behind($object, $name, $s, 'get', 'get') !== null)) {
            return $this->passOn($object, $instance, $name, $kind, fn (Obj $instance) => $this->quietProperty($instance, $name, $s, $isEmpty));
        }
        $class = $this->classOf($object);
        [$def, $key] = $this->locate($class, $name, $s->class);
        if ($def?->isStatic === true && array_key_exists($key, $object->props)) {
            return $object->props[$key];
        }
        if ($def === null ? array_key_exists($key, $object->props) : $this->canSee($def->visibility, $def, $s->class) && !isset($object->gone[$name])) {
            // Inside of its own hook it is only what the object keeps, which may be nothing yet.
            return (isset($def->hooks['get']) && !self::isInHook($name, $object, $s)) || array_key_exists($key, $object->props) || ($def !== null && self::isVirtual($def)) ? $this->getProperty($object, $name, $s) : null;
        }
        // PHP asks __isset() when there is one, unless this is inside of it, and goes on to __get().
        if (($isEmpty || ($class->getMethod('__isset') !== null && !isset($this->guards[spl_object_id($object) . "::isset::{$name}"]))) && !$this->hasMagic($object, $name)) {
            return null;
        }
        if ($class->getMethod('__get') === null || isset($this->guards[spl_object_id($object) . "::get::{$name}"])) {
            return null;
        }
        return $this->getProperty($object, $name, $s);
    }

    /** @return array{bool, mixed} whether array_column() finds a property in an object, and its value */
    public function readColumn(Obj $object, string $name, ?Scope $s): array
    {
        $object = $object->lazy === null && $object->instance === null ? $object : $this->realize($object);
        $s ??= $this->current;
        [$def, $key] = $this->locate($this->classOf($object), $name, $s?->class);
        $isThere = ($def === null || $this->canSee($def->visibility, $def, $s?->class)) && !isset($object->gone[$name]) && (array_key_exists($key, $object->props) || isset($def->hooks['get']));
        return $isThere || $this->hasMagic($object, $name) ? [true, $this->getProperty($object, $name, $s)] : [false, null];
    }

    /** What `__isset` says of a property. Inside of it the same property is only what the object has. */
    private function hasMagic(Obj $object, string $name): bool
    {
        $guard = spl_object_id($object) . "::isset::{$name}";
        if (isset($this->guards[$guard]) || $this->classOf($object)->getMethod('__isset') === null) {
            return false;
        }
        $this->guards[$guard] = true;
        try {
            return $this->isTruthy($this->callMethod($object, '__isset', [$name]));
        } finally {
            unset($this->guards[$guard]);
        }
    }

    /** The place an expression names, by reference, created as PHP creates it. */
    /** @param bool $isTarget whether the value itself may be replaced, and not only what is inside of it */
    private function &ref(Expr $e, Scope $s, bool $isTarget = false, string $use = 'array'): mixed
    {
        switch ($e::class) {
            case Expr\Variable::class:
                $name = is_string($e->name) ? $e->name : $this->variableName($e, $s);
                if ($name === 'this') {
                    $object = $s->object;
                    return $object;
                }
                if ($name === 'GLOBALS' && $this->globals !== null) {
                    return $this->globals->vars;
                }
                if (isset(self::SUPERGLOBALS[$name]) && $this->program->isWhole) {
                    return $this->superglobal($name);
                }
                if ($this->isCommandLine && isset(self::SUPERGLOBALS[$name]) && $this->globals !== null) {
                    $this->bringGlobal($name);
                    return $this->globals->vars[$name];
                }
                if ($isTarget && $s === $this->globals) {
                    $this->shared[$name] = true;
                }
                return $s->vars[$name];
            case Expr\ArrayDimFetch::class:
                $base = &$this->ref($e->var, $s);
                $key = $e->dim === null ? null : $this->eval($e->dim, $s);
                return $this->refElement($base, $key, $e->dim !== null, $isTarget, $use);
            case Expr\PropertyFetch::class:
                $object = $this->evalOwner($e->var, $s);
                $name = $this->memberName($e->name, $s);
                if (!$object instanceof Obj) {
                    throw $this->error('Error', "Attempt to " . ($this->isCommandLine ? 'modify' : 'assign') . " property \"{$name}\" on " . Types::nameOf($object));
                }
                return $this->refProperty($object, $name, $s, $isTarget);
            case Expr\StaticPropertyFetch::class:
                [$class, $name] = $this->locateStatic($e, $s, 'indirectly modify');
                $def = $class->properties[$name];
                if ($isTarget && $def->type !== null && $this->held !== null) {
                    if (!array_key_exists($name, $this->statics[$class->name])) {
                        if (!$this->types->convert($def->type, null, true, $class, $class)[0]) {
                            throw $this->error('Error', "Cannot access uninitialized non-nullable property {$class->name}::\${$name} by reference");
                        }
                        $this->statics[$class->name][$name] = null;
                    }
                    $place = &$this->statics[$class->name][$name];
                    $this->held->add($class->name, $def, $name);
                    return $place;
                }
                if (!$isTarget && $def->type !== null && $this->isCommandLine && in_array($this->statics[$class->name][$name] ?? null, [null, false], true)) {
                    $this->checkArray($def, $class);
                }
                if ($isTarget && $def->type !== null && !in_array(strtolower(Types::show($def->type)), ['array', 'mixed'], true)) {
                    throw $this->unsupported("A reference to a static property with a type, {$class->name}::\${$name}, is not supported");
                }
                return $this->statics[$class->name][$name];
        }
        if ($this->isCommandLine && self::isCall($e)) {
            return $this->refCall($e, $s, null);
        }
        $value = $this->eval($e, $s);
        if (!$e instanceof Literal) {
            $this->refuseReturned();
        }
        return $value;
    }

    /** Whether PHP may put an array where a property with a type has nothing. */
    private function checkArray(PropertyDef $def, ClassDef $class): void
    {
        if ($def->type !== null && !$this->types->convert($def->type, [], true, $def->class, $class)[0]) {
            throw $this->error('TypeError', "Cannot auto-initialize an array inside property {$def->class->name}::\${$def->name} of type " . Types::writeOf($def));
        }
    }

    /** The same inside of a reference that such a property holds. */
    private function checkHeldArray(mixed &$place): void
    {
        $limit = $this->held === null || $this->held->holders === [] ? null : $this->held->findArrayLimit([&$place], 0);
        if ($limit !== null) {
            throw $this->error('TypeError', "Cannot auto-initialize an array inside a reference held by {$this->held?->describe($limit)}");
        }
    }

    /**
     * Makes a property that the program changes and that is not there, as PHP does before it reads it.
     *
     * @param bool $reads whether PHP says that it was not there
     */
    private function makeProperty(Obj $object, string $name, Scope $s, bool $reads = true): bool
    {
        if ($object->isBag || $object->missing !== null || $object->lazy !== null || $object->instance !== null || $this->hosts?->owns($object, $name) === true) {
            return false;
        }
        $class = $this->classOf($object);
        [$def, $key] = $this->locate($class, $name, $s->class);
        if ($def !== null || array_key_exists($key, $object->props) || $class->isEnum() || ($class->isStub && !$class->isA('stdClass'))) {
            return false;
        }
        if ($class->getMethod('__get') !== null && !isset($this->guards[spl_object_id($object) . "::get::{$name}"])) {
            return false;
        }
        if (str_starts_with($name, "\0")) {
            throw $this->error('Error', 'Cannot access property starting with "\0"');
        }
        if ($class->node instanceof Stmt\Class_ && $class->node->isReadonly()) {
            throw $this->error('Error', "Cannot create dynamic property {$class->name}::\${$name}");
        }
        if (!$this->allowsDynamic($class)) {
            $this->deprecate("Creation of dynamic property {$class->name}::\${$name} is deprecated");
        }
        $object->props[$key] = null;
        if ($reads) {
            $this->warn("Undefined property: {$class->name}::\${$name}");
        }
        return true;
    }

    /**
     * A place in an array, or in an object that is used like one.
     *
     * @param mixed $key what is in the brackets, if anything
     * @param string $use what it is wanted for, one of Places::OF_TEXT
     * @param bool $reads whether PHP reads it too, and says when there is nothing
     */
    private function &refElement(mixed &$base, mixed $key, bool $hasKey, bool $isTarget, string $use = 'array', bool $reads = false): mixed
    {
        if ($base instanceof Obj) {
            $getter = $this->classOf($base)->getMethod('offsetGet');
            if ($this->isCommandLine && !$this->isInstance($base, 'ArrayAccess')) {
                throw $this->error('Error', "Cannot use object of type {$this->showClass($base->class)} as array");
            }
            if (!$hasKey && $this->isCommandLine) {
                $this->refuseBare($base, true);
            }
            if ($getter?->class?->isStub === true && ($getter->class->isA('ArrayObject') || $getter->class->isA('ArrayIterator'))) {
                if (!$hasKey && $this->isCommandLine) {
                    $this->warn("Indirect modification of overloaded element of {$this->showClass($base->class)} has no effect", E_NOTICE);
                    $nothing = null;
                    return $nothing;
                }
                if ($this->isCommandLine && !$key instanceof Obj && !is_array($key)) {
                    $key = $this->arrayKey($key);
                }
                if ($reads && is_array($items = $this->itemsOf($base, $key))) {
                    (new Places($this))->makeKey($items, $key, false, true);
                    unset($items);
                }
                return $this->itemOf($base, $key, false, !$hasKey);
            }
            if (!$this->isInstance($base, 'ArrayAccess')) {
                throw $this->error('Error', "Cannot use object of type {$base->class} as array");
            }
            if ($getter?->byRef === true && $this->isCommandLine) {
                [$this->wantsPlace, $this->place] = [true, null];
                $value = $this->call($getter, [$key], $base, $this->classOf($base));
                if ($this->place !== null) {
                    $this->madeReferences = true;
                    $place = &$this->place[0];
                    $this->place = null;
                    return $place;
                }
                return $value;
            }
            $value = $this->callMethod($base, 'offsetGet', [$key]);
            if ($base->class === 'WeakMap') {
                return $this->natives->weakPlace($base, $key);
            }
            if (!$value instanceof Obj) {
                $this->refuseReturned();
                $this->warn("Indirect modification of overloaded element of {$base->class} has no effect", E_NOTICE);
            }
            return $value;
        }
        if ($base === null || $base === false) {
            $this->checkHeldArray($base);
        }
        if ($base === null) {
            $base = [];
        }
        if ($base === false) {
            $base = [];
            $this->deprecate('Automatic conversion of false to array is deprecated');
        }
        if ($this->isCommandLine && (is_string($base) || is_array($base))) {
            $places = new Places($this);
            if (is_string($base)) {
                throw $places->refuseText($key, !$hasKey, $isTarget ? 'reference' : $use);
            }
            $key = $places->makeKey($base, $key, !$hasKey, $reads);
            if ($key === null) {
                $nothing = null;
                return $nothing;
            }
            return $base[$key];
        }
        if (!is_array($base)) {
            throw $this->error('Error', match (true) {
                !is_string($base) => 'Cannot use a scalar value as an array',
                !$hasKey => '[] operator not supported for strings',
                default => $isTarget ? 'Cannot create references to/from string offsets' : 'Cannot use string offset as an array',
            });
        }
        if (!$hasKey) {
            try {
                $base[] = null;
            } catch (\Error $error) {
                throw $this->translate($error);
            }
            return $base[array_key_last($base)];
        }
        return $base[$this->toKey($key)];
    }

    /** The place of an element of an ArrayObject or an ArrayIterator, or of a new one, in whatever it goes over. */
    private function &itemOf(Obj $object, mixed $key, bool $isReferred = false, bool $isLast = false): mixed
    {
        $items = &$this->itemsOf($object, $key);
        if (!is_array($items)) {
            return $this->table->place($items, $isLast ? null : $this->toKey($key), $isReferred);
        }
        if ($isLast) {
            $items[] = null;
            return $items[array_key_last($items)];
        }
        return $items[$this->toKey($key)];
    }

    /** What an ArrayObject or an ArrayIterator goes over in the end: an array, by reference, or an object. */
    private function &itemsOf(Obj $object, mixed $key): array|Obj
    {
        while (true) {
            $class = $this->classOf($object);
            while (!$class->isStub && $class->parent !== null) {
                $class = $class->parent;
            }
            if (is_array($key) || $key instanceof Obj) {
                $this->callMethod($object, 'offsetGet', [$key]);
            }
            $class = $class->name === 'RecursiveArrayIterator' ? $class->parent ?? $class : $class;
            if (($object->props[$this->locate($this->classOf($object), 'sorting', $class)[1]] ?? 0) > 0) {
                throw $this->error('Error', 'Modification of ArrayObject during sorting is prohibited');
            }
            $at = $this->locate($this->classOf($object), 'items', $class)[1];
            if (is_array($object->props[$at])) {
                return $object->props[$at];
            }
            $of = $object->props[$at] ?? $object;
            if ($of === $object || !($this->isInstance($of, 'ArrayObject') || $this->isInstance($of, 'ArrayIterator') || $this->isInstance($of, 'SplFixedArray'))) {
                return $of;
            }
            $object = $of;
        }
    }

    /** Whether an object has a property that is seen from here, for one whose other ones are elements. */
    private function hasOwn(Obj $object, string $name, ?Scope $s): bool
    {
        [$def, $key] = $this->locate($this->classOf($object), $name, $s?->class);
        return array_key_exists($key, $object->props) ? $def === null || $this->canSee($def->visibility, $def, $s?->class) : isset($def->hooks['get']);
    }

    private function &refProperty(Obj $object, string $name, Scope $s, bool $isTarget = false): mixed
    {
        if ($object->isBag && !$this->hasOwn($object, $name, $s)) {
            if ($this->classOf($object)->getMethod('offsetGet')?->class?->isStub !== true) {
                $value = $this->callMethod($object, 'offsetGet', [$name]);
                return $value;
            }
            return $this->itemOf($object, $name);
        }
        if ($object->missing !== null || ($object->lazy !== null && !$this->isAnswered($object, $name, $s, '__get', 'get'))) {
            $this->wake($object, $name);
        }
        if ($this->hosts?->owns($object, $name) === true) {
            $value = $this->hosts->readToWrite($object, $name);
            return $value;
        }
        if ($object->instance !== null && ($instance = $this->behind($object, $name, $s, 'get', 'get')) !== null) {
            $guard = spl_object_id($instance) . "::get::{$name}";
            if (!isset($this->guards[spl_object_id($object) . "::get::{$name}"]) || isset($this->guards[$guard])) {
                return $this->refProperty($instance, $name, $s, $isTarget);
            }
            $this->guards[$guard] = true;
            try {
                return $this->refProperty($instance, $name, $s, $isTarget);
            } finally {
                unset($this->guards[$guard]);
            }
        }
        $class = $this->classOf($object);
        if ($class->isEnum()) {
            throw $this->error('Error', 'Cannot ' . (PHP_VERSION_ID < 80400 ? '' : 'indirectly ') . "modify readonly property {$class->name}::\${$name}");
        }
        [$def, $key] = $this->locate($class, $name, $s->class);
        $isOwn = $def === null ? array_key_exists($key, $object->props) : $this->canSee($def->visibility, $def, $s->class) && (!isset($object->gone[$name]) || $class->getMethod('__get') === null || isset($this->guards[spl_object_id($object) . "::get::{$name}"]));
        if (!$isOwn || (isset($def->hooks['get']) && !self::isInHook($name, $object, $s))) {
            $getter = $class->getMethod('__get');
            if ($def === null && ($getter === null || isset($this->guards[spl_object_id($object) . "::get::{$name}"]))) {
                $this->setProperty($object, $name, null, $s);
                return $object->props[$key];
            }
            if ($class->name === '__PHP_Incomplete_Class') {
                $this->natives->call('tlaphp\\incomplete', [$object, 'modify a property'], false);
            }
            $this->wantsPlace = isset($def->hooks['get']) ? $def->hooks['get']->byRef : $getter?->byRef === true && !isset($this->guards[spl_object_id($object) . "::get::{$name}"]);
            $this->place = null;
            $value = $this->getProperty($object, $name, $s);
            if ($this->place !== null) {
                $this->madeReferences = true;
                $place = &$this->place[0];
                $this->place = null;
                if ($def?->type !== null && $getter !== null && $def->hooks === [] && $place !== $value) {
                    $place = $value; // as its type converts it
                }
                return $place;
            }
            if (!$value instanceof Obj) {
                $this->refuseReturned();
                if (isset($def->hooks['get']) && !$def->hooks['get']->byRef && !($this->current?->isStub ?? false)) {
                    throw $this->error('Error', "Indirect modification of {$class->name}::\${$name} is not allowed");
                }
                $this->warn("Indirect modification of overloaded property {$class->name}::\${$name} has no effect", E_NOTICE);
            }
            return $value;
        }
        if (isset($def->hooks['set']) && !isset($def->hooks['get']) && !($object->props[$key] ?? null) instanceof Obj && !self::isInHook($name, $object, $s)) {
            throw $this->error('Error', "Indirect modification of {$class->name}::\${$name} is not allowed");
        }
        if ((!$isTarget || $def?->isReadonly === true) && ($object->props[$key] ?? null) instanceof Obj) {
            $value = $object->props[$key];
            return $value;
        }
        if ($def !== null && $def->isReadonly) {
            throw $this->error('Error', 'Cannot ' . (PHP_VERSION_ID < 80400 ? '' : 'indirectly ') . "modify readonly property {$def->class->name}::\${$name}");
        }
        if ($def !== null && !$this->canSee($def->writeVisibility, $def, $s->class)) {
            if (($object->props[$key] ?? null) instanceof Obj) {
                $value = $object->props[$key]; // what is done to the object does not change the property
                return $value;
            }
            throw $this->error('Error', "Cannot indirectly modify {$def->writeVisibility}(set) property {$def->class->name}::\${$name} from " . $this->describeScope($s));
        }
        if ($isTarget && $def?->type !== null) {
            if (!array_key_exists($key, $object->props)) {
                if (!$this->types->convert($def->type, null, true, $def->class, $class)[0]) {
                    throw $this->error('Error', "Cannot access uninitialized non-nullable property {$class->name}::\${$name} by reference");
                }
                $object->props[$key] = null;
            }
            if ($this->held !== null) {
                $place = &$object->props[$key];
                $this->held->add($object, $def, $key);
                return $place;
            }
            $this->typedReferences[] = [\WeakReference::create($object), $def, $key];
            return $object->props[$key];
        }
        if ($def?->type !== null) {
            $type = strtolower(ltrim(Types::show($def->type), '?'));
            if ($this->isCommandLine && in_array($object->props[$key] ?? null, [null, false], true)) {
                $this->checkArray($def, $class);
            } elseif (!$this->isCommandLine && preg_match('/\b(array|iterable|mixed)\b/', $type) !== 1) {
                throw $this->unsupported("A reference to \${$name}, which is {$type}, is not supported");
            }
            if (!array_key_exists($key, $object->props)) {
                // `$this->items[] = 1` on an uninitialized array property creates it.
                $object->props[$key] = [];
            }
        }
        return $object->props[$key];
    }

    /**
     * Evaluates the parts of a target that PHP evaluates before the value assigned to it.
     *
     * @param string|null $how it is used: to 'write' it, for a 'step' that reads it first, or to 'unset' it
     */
    private function freeze(Expr $e, Scope $s, ?string $how = null): Expr
    {
        if ($e instanceof Expr\ArrayDimFetch) {
            $var = $this->freeze($e->var, $s, $how);
            $dim = $e->dim === null || ($e->dim instanceof Expr\Variable && is_string($e->dim->name)) || $e->dim instanceof Scalar ? $e->dim : new Literal($this->eval($e->dim, $s), $e->getAttributes());
            return $var === $e->var && $dim === $e->dim ? $e : new Expr\ArrayDimFetch($var, $dim, $e->getAttributes());
        }
        if ($e instanceof Expr\PropertyFetch) {
            $var = $this->isCommandLine && self::isPlace($e->var) ? $this->freeze($e->var, $s, $how) : ($e->var instanceof Expr\Variable ? $e->var : new Literal($how !== null ? $this->evalOwner($e->var, $s, $how) : $this->eval($e->var, $s), $e->getAttributes()));
            $name = $e->name instanceof Node\Identifier || $this->isReadLate($e->name, $how) ? $e->name : new Literal($this->memberName($e->name, $s), $e->getAttributes());
            return $var === $e->var && $name === $e->name ? $e : new Expr\PropertyFetch($var, $name, $e->getAttributes());
        }
        if ($e instanceof Expr\StaticPropertyFetch && !$e->name instanceof Node\VarLikeIdentifier) {
            return new Expr\StaticPropertyFetch($e->class, new Node\VarLikeIdentifier($this->toString($this->eval($e->name, $s))), $e->getAttributes());
        }
        if ($e instanceof Expr\Variable && !is_string($e->name) && !$this->isReadLate($e->name, $how)) {
            return new Expr\Variable($this->variableName($e, $s), $e->getAttributes());
        }
        return $e;
    }

    /** Has the call whose element is assigned run once: what it returned is kept in a variable. */
    private function remindCall(Expr $e, string $memo, Scope $s): Expr
    {
        if (!$e instanceof Expr\ArrayDimFetch) {
            return $e;
        }
        if (self::isCall($e->var)) {
            $s->vars[$memo] = &$this->refCall($e->var, $s, null);
            return new Expr\ArrayDimFetch(new Expr\Variable($memo, $e->getAttributes()), $e->dim, $e->getAttributes());
        }
        $var = $this->remindCall($e->var, $memo, $s);
        return $var === $e->var ? $e : new Expr\ArrayDimFetch($var, $e->dim, $e->getAttributes());
    }

    /** Freezes the target of an assignment. */
    private function aim(Expr $var, Expr $value, Scope $s, ?string $how): Expr
    {
        $target = $this->freeze($var, $s, $how);
        if ($target instanceof Expr\ArrayDimFetch && $value instanceof Expr\Variable && is_string($value->name) && !isset($s->vars[$value->name]) && $this->isCommandLine) {
            return $this->settleKeys($target, $s); // PHP misses a key first, and then the value
        }
        return $target;
    }

    /** Evaluates the keys that are plain variables too. */
    private function settleKeys(Expr $e, Scope $s): Expr
    {
        if (!$e instanceof Expr\ArrayDimFetch) {
            return $e;
        }
        return new Expr\ArrayDimFetch($this->settleKeys($e->var, $s), $e->dim instanceof Expr\Variable ? new Literal($this->eval($e->dim, $s), $e->getAttributes()) : $e->dim, $e->getAttributes());
    }

    /** Whether it is a plain variable with a name for something, which PHP reads after the value that is assigned. */
    private function isReadLate(Node $name, ?string $how): bool
    {
        return $how === 'write' && $this->isCommandLine && $name instanceof Expr\Variable && is_string($name->name);
    }

    /** The value of the variable or property that an element of an element belongs to. */
    private function findRoot(Expr $e, Scope $s): mixed
    {
        while ($e instanceof Expr\ArrayDimFetch) {
            $e = $e->var;
        }
        return $this->quiet($e, $s);
    }

    /** Gives a place a value, and says which one it got. */
    private function assign(Expr $target, mixed $value, Scope $s): mixed
    {
        if ($target instanceof Expr\Variable && is_string($target->name) && $target->name !== 'this' && !isset(self::SUPERGLOBALS[$target->name]) && ($this->held === null || $this->held->holders === [])) {
            return $s->vars[$target->name] = $value;
        }
        return $this->assignOther($target, $value, $s);
    }

    private function assignOther(Expr $target, mixed $value, Scope $s): mixed
    {
        switch ($target::class) {
            case Expr\Variable::class:
                if (!is_string($target->name)) {
                    $name = $this->variableName($target, $s);
                    $s->vars[$name] = $name === 'this' ? throw $this->error('Error', 'Cannot re-assign $this') : $value;
                    return $value;
                }
                if ($target->name === 'this' && $this->isCommandLine) {
                    throw $this->error('Error', 'Cannot re-assign $this');
                }
                if (isset(self::SUPERGLOBALS[$target->name]) && ($this->program->isWhole || $this->isCommandLine)) {
                    if ($this->isCommandLine && $this->globals !== null) {
                        return $this->globals->vars[$target->name] = $value;
                    }
                    return $this->superglobals[$target->name] = $value;
                }
                if ($this->held !== null && $this->held->holders !== []) {
                    $value = $this->held->convert($s->vars, $target->name, $value, $s->function->isStrict);
                }
                $s->vars[$target->name] = $value;
                return $value;
            case Expr\PropertyFetch::class:
                $object = $this->isCommandLine ? $this->evalOwner($target->var, $s) : $this->eval($target->var, $s);
                $name = $this->memberName($target->name, $s);
                if (!$object instanceof Obj) {
                    throw $this->error('Error', "Attempt to assign property \"{$name}\" on " . Types::nameOf($object));
                }
                return $this->setProperty($object, $name, $value, $s);
            case Expr\ArrayDimFetch::class:
                $base = &$this->ref($target->var, $s);
                $key = $target->dim === null ? null : $this->eval($target->dim, $s);
                if ($base instanceof Obj) {
                    if ($this->isCommandLine && $key instanceof Obj && $this->isPlainStorage($base, 'offsetSet')) {
                        $this->callMethod($base, 'put_', [$key, $value]);
                        return $value;
                    }
                    if (!$this->isInstance($base, 'ArrayAccess')) {
                        throw $this->error('Error', "Cannot use object of type {$base->class} as array");
                    }
                    $this->callMethod($base, 'offsetSet', [$key, $value]);
                    return $value;
                }
                if ($base === null || $base === false) {
                    $this->checkHeldArray($base);
                    if ($base === false) {
                        $this->deprecate('Automatic conversion of false to array is deprecated');
                    }
                    $base = [];
                }
                $isText = is_string($base);
                $value = $isText && $value instanceof Obj && $this->isCommandLine ? $this->toString($value) : $value;
                if (!$isText && !is_array($base) && $this->isCommandLine) {
                    throw $this->error('Error', 'Cannot use a scalar value as an array');
                }
                if ($this->held !== null && $this->held->holders !== [] && is_array($base) && $target->dim !== null) {
                    $value = $this->held->convert($base, $this->toKey($key), $value, $s->function->isStrict);
                }
                try {
                    if ($target->dim === null) {
                        $base[] = $value;
                    } else {
                        $base[$this->toKey($key, $isText ? 'on string' : 'on array')] = $value;
                    }
                } catch (\Error $error) {
                    throw $this->translate($error);
                }
                if (!$isText) {
                    return $value;
                }
                if (!is_string($base)) {
                    return null; // the handler of a warning took it away
                }
                $at = is_float($key) && (is_nan($key) || abs($key) >= PHP_INT_MAX) ? 0 : (int) $key;
                if ($this->isCommandLine && $at < -strlen($base)) {
                    return null;
                }
                return $base[$at < 0 ? strlen($base) + $at : $at];
            case Expr\StaticPropertyFetch::class:
                [$class, $name] = $this->locateStatic($target, $s, 'modify');
                $type = $class->properties[$name]->type;
                if ($type !== null) {
                    [$fits, $converted] = $this->types->convert($type, $value, $s->function->isStrict, $class, $class);
                    $value = $fits ? $converted : throw $this->error('TypeError', 'Cannot assign ' . Types::nameOf($value) . " to property {$class->name}::\${$name} of type " . Types::writeOf($class->properties[$name]));
                }
                if ($this->held !== null && $this->held->holders !== []) {
                    $value = $this->held->convert($this->statics[$class->name], $name, $value, $s->function->isStrict);
                }
                $this->statics[$class->name][$name] = $value;
                return $value;
            case Expr\List_::class:
            case Expr\Array_::class:
                if (!is_array($value) && !$value instanceof Obj && $value !== null && PHP_VERSION_ID >= 80500 && $this->isCommandLine && !self::bindsParts($target)) {
                    foreach ($target->items as $item) {
                        if ($item !== null) {
                            if ($item->key !== null) {
                                $this->eval($item->key, $s);
                            }
                            $this->warn('Cannot use ' . (self::isResource($value) ? 'resource' : get_debug_type($value)) . ' as array');
                            $this->assign($item->value, null, $s);
                        }
                    }
                    return $value;
                }
                if ($this->isCommandLine && self::bindsParts($target)) {
                    $this->bindParts($target, $value, $s);
                    return $value;
                }
                if ($value instanceof Obj && !$this->isInstance($value, 'ArrayAccess')) {
                    throw $this->error('Error', "Cannot use object of type {$value->class} as array");
                }
                if (!is_array($value) && !$value instanceof Obj) {
                    if (PHP_VERSION_ID >= 80500 && $value !== null) {
                        $complaint = 'Cannot use ' . (self::isResource($value) ? 'resource' : get_debug_type($value)) . ' as array';
                    }
                    $value = null; // each variable gets null
                }
                foreach ($target->items as $index => $item) {
                    if ($item === null) {
                        continue;
                    }
                    if ($item->byRef || $item->unpack) {
                        throw $this->unsupported('Destructuring by reference is not supported');
                    }
                    $key = $item->key === null ? $index : $this->eval($item->key, $s);
                    if (isset($complaint)) {
                        $this->warn($complaint);
                    }
                    $part = $value === null ? null : ($value instanceof Obj ? $this->callMethod($value, 'offsetGet', [$key]) : $value[$this->toKey($key)]);
                    $this->assign($item->value, $part, $s);
                }
                return $value;
        }
        throw $this->unsupported('This cannot be assigned to');
    }

    private function &assignReference(Expr\AssignRef $e, Scope $s): mixed
    {
        $this->madeReferences = true;
        if (self::isPlace($e->expr)) {
            $source = &$this->ref($e->expr, $s, true);
        } elseif (self::isCall($e->expr)) {
            $source = &$this->refCall($e->expr, $s, 'Only variables should be assigned by reference');
        } elseif ($e->expr instanceof Expr\New_ && !$this->isCommandLine) {
            throw $this->unsupported('This reference is not supported');
        } else {
            $source = $this->eval($e->expr, $s);
        }
        $this->bindReference($e->var, $source, $s);
        $this->destroyDue(); // of what was there, before the value is read
        return $source;
    }

    /** Whether a list takes a reference to a part of what it is given. */
    private static function bindsParts(Expr $target): bool
    {
        if (!$target instanceof Expr\List_ && !$target instanceof Expr\Array_) {
            return false;
        }
        foreach ($target->items as $item) {
            if ($item !== null && ($item->byRef || self::bindsParts($item->value))) {
                return true;
            }
        }
        return false;
    }

    private function bindParts(Expr $target, mixed &$source, Scope $s): void
    {
        if (!$target instanceof Expr\List_ && !$target instanceof Expr\Array_) {
            throw $this->unsupported('This reference is not supported');
        }
        $this->madeReferences = true;
        if ($this->isCommandLine) {
            if (!is_array($source) && !$source instanceof Obj) {
                $complaint = $source === null || PHP_VERSION_ID < 80500 ? null : 'Cannot use ' . (self::isResource($source) ? 'resource' : get_debug_type($source)) . ' as array';
                $source = $source === false ? null : $source;
            }
            foreach ($target->items as $index => $item) {
                if ($item === null) {
                    continue;
                }
                $key = $item->key === null ? $index : $this->eval($item->key, $s);
                if ($item->byRef) {
                    $place = &$this->refElement($source, $key, true, true);
                    $this->bindReference($item->value, $place, $s);
                    unset($place);
                } elseif (self::bindsParts($item->value)) {
                    $this->bindParts($item->value, $this->refElement($source, $key, true, true), $s);
                } else {
                    if (isset($complaint) && !is_array($source)) {
                        $this->warn($complaint);
                    }
                    $this->assign($item->value, is_array($source) || $source instanceof Obj ? $this->link(new Expr\ArrayDimFetch(new Literal($source, []), new Literal($key, [])), $s) : null, $s);
                }
            }
            return;
        }
        $source ??= [];
        if (!is_array($source)) {
            throw $this->unsupported('Destructuring by reference is only supported on arrays');
        }
        foreach ($target->items as $index => $item) {
            if ($item === null) {
                continue;
            }
            $key = $this->toKey($item->key === null ? $index : $this->eval($item->key, $s));
            if ($item->byRef) {
                $this->bindReference($item->value, $source[$key], $s);
            } elseif (self::bindsParts($item->value)) {
                $this->bindParts($item->value, $source[$key], $s);
            } else {
                $this->assign($item->value, $source[$key] ?? null, $s);
            }
        }
    }

    /** Makes a place refer to another one. */
    private function bindReference(Expr $target, mixed &$source, Scope $s): void
    {
        if ($target instanceof Expr\Variable) {
            $s->vars[$this->variableName($target, $s)] = &$source;
            return;
        }
        if ($target instanceof Expr\ArrayDimFetch) {
            $base = &$this->ref($target->var, $s);
            if ($this->isCommandLine && !is_array($base) && !$base instanceof Obj) {
                $key = $target->dim === null ? null : $this->eval($target->dim, $s);
                $place = &$this->refElement($base, $key, $target->dim !== null, true);
                unset($place);
                $base[$target->dim === null ? array_key_last($base) : $this->toKey($key)] = &$source;
                return;
            }
            $base ??= [];
            if (is_array($base)) {
                if ($target->dim === null) {
                    try {
                        $base[] = &$source;
                    } catch (\Error $error) {
                        throw $this->translate($error);
                    }
                } else {
                    $base[$this->toKey($this->eval($target->dim, $s))] = &$source;
                }
                return;
            }
            if ($base instanceof Obj && $this->isInstance($base, 'ArrayAccess')) {
                $getter = $this->classOf($base)->getMethod('offsetGet');
                $key = $target->dim === null ? null : $this->eval($target->dim, $s);
                $isOfPhp = $getter?->class?->isStub === true;
                if ($isOfPhp && $target->dim !== null && ($getter->class->isA('ArrayObject') || $getter->class->isA('ArrayIterator'))) {
                    $items = &$this->itemsOf($base, $key);
                    if (!is_array($items)) {
                        throw $this->unsupported('A reference as an element of an object that goes over the properties of another one is not supported');
                    }
                    $items[$this->toKey($key)] = &$source;
                    return;
                }
                $value = $isOfPhp && $target->dim === null ? null : $this->callMethod($base, 'offsetGet', [$key]);
                if ($base->class === 'WeakMap' && $key !== null) {
                    $this->natives->bindWeakPlace($base, $key, $source);
                    return;
                }
                if ($getter?->byRef !== true && !$value instanceof Obj) {
                    $this->warn("Indirect modification of overloaded element of {$base->class} has no effect", E_NOTICE);
                }
                throw $this->error('Error', 'Cannot assign by reference to an array dimension of an object');
            }
            if ($base instanceof Obj) {
                throw $this->error('Error', "Cannot use object of type {$base->class} as array");
            }
            if ($base !== false && !is_string($base)) {
                throw $this->error('Error', 'Cannot use a scalar value as an array');
            }
        }
        if ($target instanceof Expr\StaticPropertyFetch) {
            [$class, $name] = $this->locateStatic($target, $s, 'indirectly modify');
            if ($class->properties[$name]->type === null) {
                $this->statics[$class->name][$name] = &$source;
                return;
            }
        }
        if ($target instanceof Expr\StaticPropertyFetch && $this->held !== null) {
            [$class, $name] = $this->locateStatic($target, $s, 'indirectly modify');
            $def = $class->properties[$name];
            $this->checkHolder($def, $class, $source, $s);
            $this->statics[$class->name][$name] = &$source;
            $this->held->add($class->name, $def, $name);
            return;
        }
        if ($target instanceof Expr\PropertyFetch && $this->held !== null) {
            $object = $this->evalOwner($target->var, $s);
            $name = $this->memberName($target->name, $s);
            if (!$object instanceof Obj) {
                throw $this->error('Error', "Attempt to modify property \"{$name}\" on " . Types::nameOf($object));
            }
            $this->bindProperty($object, $name, $source, $s);
            return;
        }
        if ($target instanceof Expr\PropertyFetch) {
            $object = $this->eval($target->var, $s);
            $name = $this->memberName($target->name, $s);
            [$def, $key] = $object instanceof Obj ? $this->locate($this->classOf($object), $name, $s->class) : [null, $name];
            if ($object instanceof Obj && $def?->isStatic === true) {
                if (!$this->canSee($def->visibility, $def, $s->class)) {
                    throw $this->error('Error', "Cannot access {$def->visibility} property {$object->class}::\${$name}");
                }
                $this->warn("Accessing static property {$object->class}::\${$name} as non static", E_NOTICE);
                $def = null;
            }
            if ($object instanceof Obj && ($def?->isReadonly === true || $this->classOf($object)->isEnum())) {
                throw $this->error('Error', 'Cannot ' . (PHP_VERSION_ID < 80400 ? '' : 'indirectly ') . 'modify readonly property ' . ($def->class->name ?? $object->class) . "::\${$name}");
            }
            if ($object instanceof Obj && $def?->type !== null && !$def->isReadonly && $def->hooks === [] && $this->canSee($def->visibility, $def, $s->class) && $this->canSee($def->writeVisibility, $def, $s->class)) {
                [$fits, $converted] = $this->types->convert($def->type, $source, true, $def->class, $this->classOf($object));
                if (!$fits || $converted !== $source) {
                    throw $this->unsupported("A reference to a value that \${$name} cannot hold is not supported");
                }
                $object->props[$key] = &$source;
                $this->typedReferences[] = [\WeakReference::create($object), $def, $key];
                return;
            }
            if ($object instanceof Obj && $def?->type === null && ($def === null || $this->canSee($def->visibility, $def, $s->class))) {
                $object->props[$key] = &$source;
                return;
            }
        }
        throw $this->unsupported('This reference is not supported');
    }

    /** Makes a property refer to a place, on the command line. */
    private function bindProperty(Obj $object, string $name, mixed &$source, Scope $s): void
    {
        if ($object->lazy !== null || $object->missing !== null) {
            $this->wake($object, $name);
        }
        $class = $this->classOf($object);
        [$def, $key] = $this->locate($class, $name, $s->class);
        if ($def !== null && $def->hooks !== [] && !self::isInHook($name, $object, $s) && $this->canSee($def->visibility, $def, $s->class)) {
            throw $this->error('Error', 'Cannot assign by reference to overloaded object');
        }
        if ($def?->isStatic === true && $this->canSee($def->visibility, $def, $s->class)) {
            $this->warn("Accessing static property {$class->name}::\${$name} as non static", E_NOTICE);
            $def = null;
        }
        $isKnown = array_key_exists($key, $object->props);
        $isMagic = !$isKnown && ($def === null || isset($object->gone[$name])) && $class->getMethod('__get') !== null && !isset($this->guards[spl_object_id($object) . "::get::{$name}"]);
        if ($isMagic || $class->isEnum() || ($def !== null && ($def->isStatic || $def->isReadonly || ($def->hooks !== [] && !self::isInHook($name, $object, $s)) || !$this->canSee($def->visibility, $def, $s->class) || !$this->canSee($def->writeVisibility, $def, $s->class)))) {
            $place = &$this->refProperty($object, $name, $s, true);
            unset($place);
            throw $this->error('Error', 'Cannot assign by reference to overloaded object');
        }
        if ($def?->type !== null) {
            $this->checkHolder($def, $class, $source, $s);
        } elseif ($def === null && !$isKnown) {
            if ($class->node instanceof Stmt\Class_ && $class->node->isReadonly()) {
                throw $this->error('Error', "Cannot create dynamic property {$class->name}::\${$name}");
            }
            if (!$this->allowsDynamic($class)) {
                $this->deprecate("Creation of dynamic property {$class->name}::\${$name} is deprecated");
            }
        }
        unset($object->gone[$name]);
        $object->props[$key] = &$source;
        if ($def !== null) {
            $this->held?->add($object, $def, $key);
        }
    }

    /** Checks what a property with a type is to refer to, and converts it. */
    private function checkHolder(PropertyDef $def, ClassDef $class, mixed &$source, Scope $s): void
    {
        if ($def->type === null || $this->held === null) {
            return;
        }
        [$fits, $converted] = $this->types->convert($def->type, $source, $s->function->isStrict, $def->class, $class);
        $holder = $this->held->holders === [] ? null : $this->held->find([&$source], 0)[0] ?? null;
        if ($fits && $holder !== null && is_scalar($source) && $converted !== $source && $source === $source) {
            throw $this->error('TypeError', 'Reference with value of type ' . Types::nameOf($source) . " held by {$this->held->describe($holder)} is not compatible with {$this->held->describe($def)}");
        }
        if (!$fits) {
            throw $this->error('TypeError', 'Cannot assign ' . Types::nameOf($source) . " to {$this->held->describe($def)}");
        }
        if ($converted !== $source) {
            $source = $converted;
        }
    }

    /** @return array<int|string, mixed> */
    private function arrayLiteral(Expr\Array_ $e, Scope $s): array
    {
        $array = [];
        foreach ($e->items as $item) {
            if ($item === null) {
                throw $this->error('Error', 'Cannot use empty array elements in arrays');
            }
            if ($item->unpack) {
                $value = $this->eval($item->value, $s);
                if (!is_array($value) && !($value instanceof Obj && $this->isInstance($value, 'Traversable'))) {
                    throw $this->error('Error', 'Only arrays and Traversables can be unpacked' . (PHP_VERSION_ID < 80400 ? '' : ', ' . Types::nameOf($value) . ' given'));
                }
                foreach (is_array($value) ? $value : $this->iterate($value) as $key => $part) {
                    if (!is_int($key) && !is_string($key)) {
                        throw $this->error('Error', 'Keys must be of type int|string during array unpacking');
                    }
                    if (is_string($key) && !is_int(array_key_first([$key => 0]))) {
                        $array[$key] = $part;
                    } else {
                        $array[] = $part;
                    }
                }
            } elseif ($item->byRef) {
                $this->madeReferences = true;
                if ($item->key === null) {
                    $array[] = &$this->ref($item->value, $s, true);
                } else {
                    $array[$this->toKey($this->eval($item->key, $s))] = &$this->ref($item->value, $s, true);
                }
            } elseif ($item->key === null) {
                $array[] = $this->eval($item->value, $s);
            } else {
                $key = $this->toKey($this->eval($item->key, $s));
                $array[$key] = $this->eval($item->value, $s);
            }
        }
        return $array;
    }

    private function constantFetch(Expr\ConstFetch $e): mixed
    {
        switch ($e->name->toLowerString()) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'null':
                return null;
        }
        $namespaced = $e->name->getAttribute('namespacedName');
        return $this->readConstant($e->name->toString(), $namespaced instanceof Node\Name ? $namespaced->toString() : null);
    }

    /** Whether a test of the project runs, which gets things ready for the request that the scenario is about. */
    public bool $isArranging = false;
    /** @var array<string, string> the file whose define() made a constant */
    public array $definedIn = [];
    /** @var array<string, array{Stmt\Const_, string, bool}> where a constant was declared, and whether that file has strict types */
    public array $declared = [];

    /** The name of a constant as PHP keeps it, with its namespace in small letters. */
    public static function showConstant(string $name): string
    {
        $at = strrpos($name, '\\');
        return $at === false ? $name : strtolower(substr($name, 0, $at)) . substr($name, $at);
    }

    /** The name under which the program defined a constant: only its own part counts the case of its letters. */
    public function findDefined(string $name): ?string
    {
        if (array_key_exists($name, $this->defined)) {
            return $name;
        }
        $at = strrpos($name, '\\');
        if ($at !== false && $this->isCommandLine) {
            foreach (array_keys($this->defined) as $other) {
                if (strrpos((string) $other, '\\') === $at && substr((string) $other, $at) === substr($name, $at) && strcasecmp((string) $other, $name) === 0) {
                    return (string) $other;
                }
            }
        }
        return null;
    }

    /** @param string|null $namespaced the name in the namespace of the code, which comes first */
    public function readConstant(string $name, ?string $namespaced = null): mixed
    {
        foreach ([$namespaced, $name] as $one) {
            if ($one !== null && ($found = $this->findDefined($one)) !== null) {
                if (isset($this->declared[$found]) && $this->declared[$found][0]->attrGroups !== [] && !isset($this->telling[$found])) {
                    $this->tellDeprecated($this->declared[$found][0]->attrGroups, "Constant {$found}", null, $found, $this->declared[$found][1], $this->declared[$found][2]);
                }
                return $this->defined[$found];
            }
            $expr = $one === null || $this->isCommandLine ? null : $this->program->findConstant($one);
            if ($expr !== null) {
                return $this->eval($expr, $this->current ?? throw new \LogicException('No scope'));
            }
        }
        if ($name === 'PHP_SAPI' && $this->isRequest) {
            return $this->isCommandLine ? 'cgi-fcgi' : 'fpm-fcgi';
        }
        if (HostNames::hasConstant($name) && !str_contains($name, '\\') && !in_array($name, ['STDIN', 'STDOUT', 'STDERR'], true)) {
            if ($this->isCommandLine && $this->current?->isStub !== true && ($said = Deprecations::describe($name, false)) !== '') {
                $this->deprecate($said);
                return @constant($name); // the host would say it once more
            }
            return @constant($name);
        }
        if ($this->isCommandLine && in_array($name, ['STDIN', 'STDOUT', 'STDERR'], true)) {
            $this->defined[$name] = $this->natives->disk()->openStandard($name);
            $this->giveNumber($this->defined[$name], ['STDIN' => 1, 'STDOUT' => 2, 'STDERR' => 3][$name]);
            return $this->defined[$name];
        }
        if ($this->program->isWhole && in_array($name, ['STDIN', 'STDOUT', 'STDERR'], true)) {
            return $this->defined[$name] = $this->natives->openStandard(strtolower($name));
        }
        if ($name === '__COMPILER_HALT_OFFSET__' && $this->isCommandLine && ($offset = $this->program->findHalt($this->where()[0])) !== null) {
            return $offset;
        }
        $file = $this->isCommandLine ? null : $this->program->findDefining($name);
        if ($file !== null && !isset($this->included[$file])) {
            $this->includeFile($file);
            return $this->readConstant($name, $namespaced);
        }
        throw $this->isCommandLine ? $this->error('Error', 'Undefined constant "' . ($namespaced ?? $name) . '"') : $this->unsupported("The constant {$name} was not found");
    }

    private function classConstantFetch(Expr\ClassConstFetch $e, Scope $s): mixed
    {
        if ($s->isConstant) {
            $s->line = $e->getStartLine();
        }
        $class = null;
        if ($e->name instanceof Node\Identifier) {
            $name = $e->name->toString();
        } else {
            $class = $e->class instanceof Node\Name ? null : $this->resolve($e->class, $s);
            $name = $this->eval($e->name instanceof Expr ? $e->name : throw $this->unsupported('This constant is not supported'), $s);
            if (!is_string($name)) {
                throw $this->error('TypeError', 'Cannot use value of type ' . Types::nameOf($name) . ' as class constant name');
            }
        }
        if (strtolower($name) === 'class') {
            if ($e->class instanceof Node\Name && !in_array($e->class->toLowerString(), ['self', 'static', 'parent'], true)) {
                return $e->class->toString();
            }
            if ($e->class instanceof Expr) {
                $object = $this->eval($e->class, $s);
                return $object instanceof Obj ? $object->class : ($class !== null && is_string($object) ? $class->name : throw $this->error('TypeError', 'Cannot use "::class" on ' . Types::nameOf($object)));
            }
            return $this->resolve($e->class, $s, true)->name;
        }
        if ($class === null && $e->class instanceof Node\Name\FullyQualified && Program::isOfPhp($e->class->toString()) && defined("{$e->class->toString()}::{$name}") && $this->findClass($e->class->toString()) === null) {
            // The class is not modelled, but settings name its constants, for somebody who may never use them.
            $value = constant("{$e->class->toString()}::{$name}");
            if (is_scalar($value)) {
                return $value;
            }
        }
        $class ??= $this->resolve($e->class, $s);
        if ($class->node instanceof Stmt\Trait_ && $e->class instanceof Node\Name && !in_array($e->class->toLowerString(), ['self', 'static'], true) && isset($class->constants[$name])) {
            throw $this->error('Error', "Cannot access trait constant {$class->name}::{$name} directly");
        }
        return $this->classConstant($class, $name, $s, $e->class instanceof Node\Name ? $e->class->toString() : null);
    }

    private function closure(Expr\Closure|Expr\ArrowFunction $e, Scope $s): Lambda
    {
        $bound = [];
        if ($e instanceof Expr\ArrowFunction) {
            $named = $this->isCommandLine ? array_flip(Program::findVariables($e)) : $s->vars;
            foreach (array_intersect_key($s->vars, $named) as $name => $value) {
                $bound[$name] = $value;
            }
        } else {
            foreach ($e->uses as $use) {
                $name = is_string($use->var->name) ? $use->var->name : '';
                if ($use->byRef) {
                    $this->madeReferences = true;
                    $bound[$name] = &$s->vars[$name];
                } else {
                    $bound[$name] = $this->eval($use->var, $s);
                }
            }
        }
        $body = $e instanceof Expr\Closure ? $e->stmts : [];
        $generates = Program::generates($e);
        if ($generates && $e instanceof Expr\ArrowFunction) {
            $body = [new Stmt\Return_($e->expr, $e->getAttributes())];
        }
        $function = new FunctionDef($this->isCommandLine ? self::nameClosure($e, $s->function) : '{closure}', $e, $e->params, $e->returnType, $body, $s->function->file, $s->function->isStrict, $generates, $e->byRef, $s->class);
        return new Lambda($function, $bound, $e->static ? null : $s->object, $s->class, $s->static?->name);
    }

    /** What PHP calls a closure, by where it is written. */
    public static function nameClosure(Expr $e, FunctionDef $in): string
    {
        if (PHP_VERSION_ID < 80400) {
            return '{closure}';
        }
        $place = $in->name === '' ? $in->file : ($in->node instanceof Expr && str_starts_with($in->name, '{') ? $in->name : "{$in->getMethodName()}()");
        return "{closure:{$place}:{$e->getStartLine()}}";
    }

    private function match(Expr\Match_ $e, Scope $s): mixed
    {
        $subject = $this->eval($e->cond, $s);
        $default = null;
        foreach ($e->arms as $arm) {
            if ($arm->conds === null) {
                $default = $arm;
                continue;
            }
            foreach ($arm->conds as $cond) {
                if ($this->eval($cond, $s) === $subject) {
                    return $this->eval($arm->body, $s);
                }
            }
        }
        if ($default !== null) {
            return $this->eval($default->body, $s);
        }
        if (!$this->isCommandLine && !$subject instanceof Obj) {
            try {
                return match ($subject) {
                };
            } catch (\UnhandledMatchError $error) {
                throw $this->translate($error); // the settings of the host say how much it tells
            }
        }
        throw $this->error('UnhandledMatchError', 'Unhandled match case ' . match (true) {
            $subject instanceof Obj && $this->classOf($subject)->isEnum() => PHP_VERSION_ID < 80300 ? "of type {$subject->class}" : "{$subject->class}::{$subject->props['name']}",
            $subject instanceof Obj => 'of type ' . $this->showClass($subject->class),
            is_array($subject) => 'of type array',
            $this->isCommandLine && $this->settings()->isOn('zend.exception_ignore_args') => 'of type ' . (is_bool($subject) ? 'bool' : Types::nameOf($subject)),
            is_string($subject) && $this->isCommandLine && $this->settings()->get('zend.exception_string_param_max_len') === '0' => 'of type string',
            is_string($subject) => "'" . Dumper::escape(substr($subject, 0, 15)) . (strlen($subject) > 15 ? '...' : '') . "'",
            default => $this->dumper->export($subject),
        });
    }

    /**
     * What clone() of PHP 8.5 does with its second argument.
     *
     * @param array<int|string, mixed> $with
     */
    public function cloneWith(mixed $value, array $with): Obj
    {
        $copy = $this->clone($value);
        $id = spl_object_id($copy);
        $this->cloning[$id] = array_map(static fn () => true, $copy->props);
        try {
            foreach ($with as $name => $item) {
                if ($this->isCommandLine && \ReflectionReference::fromArrayElement($with, $name) !== null) {
                    throw $this->error('Error', 'Cannot assign by reference when cloning with updated properties');
                }
                $this->setProperty($copy, (string) $name, $item, $this->current);
            }
        } finally {
            unset($this->cloning[$id]);
        }
        return $copy;
    }

    public function clone(mixed $value): Obj
    {
        if (!$value instanceof Obj) {
            throw PHP_VERSION_ID < 80500 ? $this->error('Error', '__clone method called on non-object') : $this->error('TypeError', 'clone(): Argument #1 ($object) must be of type object, ' . Types::nameOf($value) . ' given');
        }
        $class = $this->classOf($value);
        if ($class->isEnum()) {
            throw $this->error('Error', "Trying to clone an uncloneable object of class {$class->name}");
        }
        if (in_array($class->name, ['Random\Engine\Secure', 'Random\Randomizer'], true)) {
            throw $this->error('Error', "Trying to clone an uncloneable object of class {$class->name}");
        }
        if ($value instanceof GeneratorObj) {
            throw $this->error('Error', 'Trying to clone an uncloneable object of class Generator');
        }
        $hook = PHP_VERSION_ID < 80500 && $class->name === 'Directory' ? null : $class->getMethod('__clone');
        if ($hook?->visibility === 'private' && $hook->class?->isStub === true) {
            // PHP has no copies of its exceptions, however they are asked for.
            throw $this->error('Error', "Trying to clone an uncloneable object of class {$class->name}");
        }
        if ($hook !== null && $this->current !== null && !$this->current->isStub && !$this->canSee($hook->visibility, $hook, $this->current->class)) {
            throw $this->error('Error', "Call to {$hook->visibility} " . (PHP_VERSION_ID < 80500 ? '' : 'method ') . ($hook->class->name ?? $class->name) . "::__clone() from " . ($this->current->class === null ? 'global scope' : "scope {$this->current->class->name}"));
        }
        $this->wake($value);
        if ($value->instance !== null) {
            $copy = clone $value;
            $copy->renumber();
            $copy->instance = $this->clone($value->instance);
            return $copy;
        }
        $host = $value->host === null ? null : $this->hosts?->copy($value);
        $copy = clone $value;
        $copy->rounds = 0;
        $copy->renumber();
        if ($this->isCommandLine && $class->name === 'WeakMap') {
            $this->natives->copyWeak($value, $copy);
        }
        if ($value instanceof Lambda && $copy instanceof Lambda && isset($this->lambdaIds[$value], $this->staticVariables[$key = 'lambda' . $this->identify($value)])) {
            // It goes on alone from where the static variables of the first one are.
            $this->staticVariables['lambda' . $this->identify($copy)] = array_map(static fn (mixed $value) => $value, $this->staticVariables[$key]);
        }
        if ($host !== null) {
            $this->hosts?->attach($copy, $host);
        }
        if (isset($this->proxies[$value])) {
            $this->proxies[$copy] = true;
        }
        if ($this->held !== null && $this->held->holders !== []) {
            foreach ($class->slots as $key => $def) {
                $this->held->add($copy, $def, $key);
            }
        }
        $own = $class->getMethod('clone_');
        if ($own?->class?->isStub === true) {
            $this->call($own, [$value], $copy, $class);
        }
        if ($hook !== null) {
            $id = spl_object_id($copy);
            $this->cloning[$id] = array_map(static fn () => true, $copy->props);
            $this->call($hook, [], $copy, $class);
            unset($this->cloning[$id]);
        }
        return $copy;
    }

    /** Whether a stand-in has the very properties of PHP, as those of its exceptions do. */
    public function isErrorOfPhp(ClassDef $class): bool
    {
        return ($class->isA('Throwable') && basename($class->file) === 'php.php') || ($class->isStub && in_array($class->name, ['Directory', 'php_user_filter', 'StreamBucket', 'Uri\\WhatWg\\InvalidUrlException', 'Uri\\WhatWg\\UrlValidationError'], true));
    }

    private function hasStubProperties(ClassDef $class): bool
    {
        foreach ($class->properties as $property) {
            if ($property->class->isStub && !$this->isErrorOfPhp($property->class)) {
                return true;
            }
        }
        return false;
    }

    /** What settype() makes of a value. */
    public function castTo(string $type, mixed $value): mixed
    {
        $of = new Expr\Variable('value');
        $cast = match ($type) {
            'array' => new Expr\Cast\Array_($of),
            'object' => new Expr\Cast\Object_($of),
            'string' => new Expr\Cast\String_($of),
            'bool', 'boolean' => new Expr\Cast\Bool_($of),
            'int', 'integer' => new Expr\Cast\Int_($of),
            'float', 'double' => new Expr\Cast\Double($of),
            'null' => null,
            'resource' => throw $this->error('ValueError', 'Cannot convert to resource type'),
            default => throw $this->error('ValueError', 'settype(): Argument #2 ($type) must be a valid type'),
        };
        return $cast === null ? null : $this->cast($cast, $value, $this->current ?? throw new \LogicException('A cast needs a scope'));
    }

    private function cast(Expr\Cast $e, mixed $value, Scope $s): mixed
    {
        if (is_float($value) && is_nan($value) && $e instanceof Expr\Cast\Object_ && PHP_VERSION_ID >= 80500) {
            $this->warn('unexpected NAN value was coerced to object');
        }
        if ($value instanceof Obj && !$e instanceof Expr\Cast\Bool_) {
            if ($e instanceof Expr\Cast\String_) {
                return $this->toString($value);
            }
            if ($e instanceof Expr\Cast\Object_) {
                return $value;
            }
            if ($e instanceof Expr\Cast\Array_) {
                if ($value instanceof Lambda) {
                    return [$value];
                }
                $value = $this->peek($value);
                $class = $this->classOf($value);
                if ($this->isXml($value)) {
                    return $this->callMethod($value, 'dump_');
                }
                if ($class->isA('ArrayObject') || $class->isA('ArrayIterator')) {
                    // PHP gives what is in it, and not its properties.
                    return $this->call($class->getMethod('cast_'), [], $value, $class);
                }
                if ($this->hosts?->getHost($value) !== null || $class->getMethod('dump_')?->class?->isStub === true) {
                    return array_map(static fn (array $member) => $member[0], array_filter($this->listMembers($value), static fn (array $member) => count($member) === 1));
                }
                if ($class->isStub ? !$class->isA('stdClass') && !$this->isErrorOfPhp($class) : $this->hasStubProperties($class)) {
                    throw $this->unsupported("(array) on {$class->name} is not supported, because its properties here are those of a stand-in");
                }
                $this->look($value);
                $array = [];
                foreach ($this->listSlots($value) as $key => $property) {
                    if (array_key_exists($key, $value->props)) {
                        $name = match ($property?->visibility) {
                            null => self::plainKey($key),
                            'private' => "\0{$property->class->name}\0{$property->name}",
                            'protected' => "\0*\0{$property->name}",
                            default => $property->name,
                        };
                        if (\ReflectionReference::fromArrayElement($value->props, $key) !== null) {
                            $array[$name] = &$value->props[$key];
                        } else {
                            $array[$name] = $value->props[$key];
                        }
                    }
                }
                return $array;
            }
            if ($this->isXml($value)) {
                return $this->callMethod($value, 'cast_', [$e instanceof Expr\Cast\Int_ ? 'int' : 'float']);
            }
            $this->warn("Object of class {$value->class} could not be converted to " . ($e instanceof Expr\Cast\Int_ ? 'int' : 'float'));
            return $e instanceof Expr\Cast\Int_ ? 1 : 1.0;
        }
        if (($e instanceof Expr\Cast\Int_ || $e instanceof Expr\Cast\Double) && self::isResource($value)) {
            $value = $this->resourceNumber($value);
        }
        return match (true) {
            $e instanceof Expr\Cast\Int_ => (int) $value,
            $e instanceof Expr\Cast\Double => (float) $value,
            $e instanceof Expr\Cast\String_ => $this->toString($value),
            $e instanceof Expr\Cast\Bool_ => $this->isTruthy($value),
            $e instanceof Expr\Cast\Array_ => (array) $value,
            default => new Obj('stdClass', is_array($value) ? $value : ($value === null ? [] : ['scalar' => $value])),
        };
    }

    /** @var array<int, int> the number that the program sees of a resource, by that of the host */
    private array $resources = [];
    /** PHP opens three streams and makes a context before a program begins. */
    private int $lastResource = 4;

    /** The number of a resource, which the host counts in another way because it has files of its own. */
    public function resourceNumber(mixed $resource): int
    {
        $id = get_resource_id($resource);
        return $this->isCommandLine ? $this->resources[$id] ??= ++$this->lastResource : $id;
    }

    public function giveNumber(mixed $resource, int $number): void
    {
        $this->resources[get_resource_id($resource)] = $number;
    }

    /** For what PHP makes resources that no program sees. */
    public function skipResources(int $count): void
    {
        $this->lastResource += $count;
    }

    public static function isResource(mixed $value): bool
    {
        return is_resource($value) || gettype($value) === 'resource (closed)';
    }

    public function toString(mixed $value): string
    {
        if ($value instanceof Lambda) {
            throw $this->error('Error', 'Object of class Closure could not be converted to string');
        }
        if (is_string($value)) {
            return $value;
        }
        if ($value instanceof Obj) {
            if ($this->classOf($value)->getMethod('__toString') === null) {
                throw $this->error('Error', "Object of class {$value->class} could not be converted to string");
            }
            return (string) $this->callMethod($value, '__toString');
        }
        return self::isResource($value) ? "Resource id #{$this->resourceNumber($value)}" : (string) $value;
    }

    public function operate(string $operator, mixed $left, mixed $right): mixed
    {
        switch ($operator) {
            case '===':
            case '!==':
                try {
                    return ($left === $right) === ($operator === '===');
                } catch (\Error $error) {
                    throw $this->translate($error); // arrays that hold themselves
                }
            case '==':
            case '!=':
            case '<>':
                return $this->compare('==', $left, $right) === ($operator === '==');
            case '<':
            case '<=':
            case '>':
            case '>=':
                return $this->compare($operator, $left, $right);
            case '<=>':
                return $this->order($left, $right);
            case '.':
                return $this->toString($left) . $this->toString($right);
            case 'xor':
                return $this->isTruthy($left) xor $this->isTruthy($right);
        }
        if ($this->xml !== null) {
            $left = $this->isXml($left) ? $this->callMethod($left, 'cast_', ['number']) : $left;
            $right = $this->isXml($right) ? $this->callMethod($right, 'cast_', ['number']) : $right;
        }
        $numbers = $this->hosts?->operate($left, $right);
        foreach ($numbers === null ? [$left, $right] : [] as $value) {
            if ($value instanceof Obj) {
                if ((is_string($left) || is_float($left)) && $this->isCommandLine && is_numeric($left) && in_array($operator, ['%', '|', '&', '^', '<<', '>>'], true) && (fmod((float) $left, 1) !== 0.0 || (is_string($left) && abs((float) $left) >= 2 ** 63))) {
                    // It looks at the left one first.
                    $this->deprecate('Implicit conversion from ' . (is_string($left) ? "float-string \"{$left}\"" : 'float ' . Dumper::writeFloat($left)) . ' to int loses precision');
                } elseif (is_string($left) && $this->isCommandLine && !is_numeric($left)) {
                    preg_match('/^\s*[+-]?(\d|\.\d)/', $left) === 1 ? $this->warn('A non-numeric value encountered') : throw $this->error('TypeError', "Unsupported operand types: string {$operator} " . (is_bool($right) ? 'bool' : Types::nameOf($right)));
                }
                throw $this->error('TypeError', 'Unsupported operand types: ' . (is_bool($left) ? 'bool' : Types::nameOf($left)) . " {$operator} " . (is_bool($right) ? 'bool' : Types::nameOf($right)));
            }
        }
        try {
            if ($numbers !== null) {
                return $this->hosts?->fromHost($this->hosts->compute($operator, ...$numbers));
            }
            return match ($operator) {
                '+' => $left + $right,
                '-' => $left - $right,
                '*' => $left * $right,
                '/' => $left / $right,
                '%' => $left % $right,
                '**' => $left ** $right,
                '&' => $left & $right,
                '|' => $left | $right,
                '^' => $left ^ $right,
                '<<' => $left << $right,
                '>>' => $left >> $right,
                default => throw $this->unsupported("The operator {$operator} is not supported"),
            };
        } catch (\Error $error) {
            throw $this->translate($error);
        }
    }

    /** @var array<int, true> the objects whose properties are being put in order now, by their ids: one that holds itself has no end */
    private array $ordered = [];

    /** What PHP finds first when it compares the properties of two objects, one by one. Those of two classes have no order: then it is 1, both ways. */
    private function orderObjects(Obj $left, Obj $right): int
    {
        if ($left === $right) {
            return 0;
        }
        if ($this->hosts !== null && ($order = $this->hosts->compare('<=>', $left, $right)) !== null) {
            return (int) $order;
        }
        if ($this->isInstance($left, 'DateTimeInterface') && $this->isInstance($right, 'DateTimeInterface')) {
            return $this->natives->toDate($left) <=> $this->natives->toDate($right);
        }
        $class = $this->classOf($left);
        if ($left instanceof Lambda && $right instanceof Lambda) {
            return self::isSameFunction($left, $right) ? 0 : 1;
        }
        if ($left->class !== $right->class || $class->isEnum() || $left instanceof GeneratorObj) {
            return 1;
        }
        if ($class->isStub && $class->name !== 'stdClass') {
            throw $this->unsupported("Ordering objects of {$class->name} is not supported");
        }
        $id = spl_object_id($left);
        if (isset($this->ordered[$id])) {
            throw $this->error('Error', 'Nesting level too deep - recursive dependency?');
        }
        $this->ordered[$id] = true;
        try {
            foreach ($left->props as $name => $value) {
                if (!array_key_exists($name, $right->props)) {
                    return 1;
                }
                $order = $this->order($value, $right->props[$name]);
                if ($order !== 0) {
                    return $order;
                }
            }
        } finally {
            unset($this->ordered[$id]);
        }
        return count($left->props) === count($right->props) ? 0 : 1;
    }

    /** Whether two arrays, or two objects of a class, have a number of BcMath in them: the host cannot compare one with a text or an integer in the other. */
    private function holdNumbers(mixed $left, mixed $right): bool
    {
        return $this->hosts?->hasNumbers === true && $left !== $right
            && ((is_array($left) && is_array($right)) || ($left instanceof Obj && $right instanceof Obj && $left->class === $right->class && !$left instanceof Lambda && !$left instanceof GeneratorObj))
            && (HostObjects::holdsNumbers($left) || HostObjects::holdsNumbers($right));
    }

    /** What PHP finds when it compares two such values, part by part: the first difference decides. */
    private function orderNumbers(mixed $left, mixed $right): int
    {
        [$ones, $others] = $left instanceof Obj && $right instanceof Obj ? [$left->props, $right->props] : [(array) $left, (array) $right];
        if (is_array($left) && count($ones) !== count($others)) {
            return count($ones) <=> count($others);
        }
        $id = $left instanceof Obj ? spl_object_id($left) : null;
        if (isset($this->ordered[$id ?? -1])) {
            throw $this->error('Error', 'Nesting level too deep - recursive dependency?');
        }
        if ($id !== null) {
            $this->ordered[$id] = true;
        }
        try {
            foreach ($ones as $name => $value) {
                if (!array_key_exists($name, $others)) {
                    return 1;
                }
                $order = $this->order($value, $others[$name]);
                if ($order !== 0) {
                    return $order;
                }
            }
        } finally {
            unset($this->ordered[$id ?? -1]);
        }
        return count($ones) === count($others) ? 0 : 1;
    }

    public function compare(string $operator, mixed $left, mixed $right): bool
    {
        if ($left instanceof Obj && $right instanceof Obj && $left !== $right) {
            // What they have is compared, so that lazy ones are filled in.
            $left = $left->lazy === null && $left->instance === null ? $left : $this->realize($left);
            $right = $right->lazy === null && $right->instance === null ? $right : $this->realize($right);
        }
        if ($this->hosts !== null && ($numbers = $this->hosts->operate($left, $right)) !== null) {
            return $this->hosts->compute($operator, ...$numbers);
        }
        if ($this->hosts !== null && $left instanceof Obj && $right instanceof Obj && $left !== $right && ($found = $this->hosts->compare($operator, $left, $right)) !== null) {
            return (bool) $found;
        }
        $holdsNumbers = $this->holdNumbers($left, $right);
        if ($holdsNumbers || ($operator !== '==' && $left instanceof Obj && $right instanceof Obj)) {
            $order = $holdsNumbers ? $this->orderNumbers(...) : $this->orderObjects(...);
            return match ($operator) {
                '==' => $order($left, $right) === 0,
                '<' => $order($left, $right) < 0,
                '<=' => $order($left, $right) <= 0,
                '>' => $order($right, $left) < 0,
                default => $order($right, $left) <= 0,
            };
        }
        [$left, $right] = $this->toComparable($left, $right, $operator === '==');
        try {
            return match ($operator) {
                '==' => $left == $right,
                '<' => $left < $right,
                '<=' => $left <= $right,
                '>' => $left > $right,
                default => $left >= $right,
            };
        } catch (\Error $error) {
            throw $this->translate($error);
        }
    }

    public function order(mixed $left, mixed $right): int
    {
        if ($this->hosts !== null && ($numbers = $this->hosts->operate($left, $right)) !== null) {
            return $this->hosts->compute('<=>', ...$numbers);
        }
        if ($this->holdNumbers($left, $right)) {
            return $this->orderNumbers($left, $right);
        }
        if ($left instanceof Obj && $right instanceof Obj) {
            return $this->orderObjects($left, $right);
        }
        [$left, $right] = $this->toComparable($left, $right, false);
        try {
            return $left <=> $right;
        } catch (\Error $error) {
            throw $this->translate($error);
        }
    }

    /** Whether two closures were made of the same function or method, and for the same object. */
    private static function isSameFunction(Lambda $left, Lambda $right): bool
    {
        return $left === $right || ($left->isMade() && $right->isMade() && $left->object === $right->object && $left->native === $right->native && $left->static === $right->static
            && $left->scope === $right->scope && $left->magic === $right->magic && $left->invokes === $right->invokes && ($left->native !== null || $left->function->name === $right->function->name));
    }

    /** @return array{mixed, mixed} values the host compares as PHP compares the originals */
    private function toComparable(mixed $left, mixed $right, bool $isEquality): array
    {
        if (!$left instanceof Obj && !$right instanceof Obj) {
            return [$left, $right];
        }
        if ($left instanceof Obj && $right instanceof Obj) {
            if ($this->isInstance($left, 'DateTimeInterface') && $this->isInstance($right, 'DateTimeInterface')) {
                return [$this->natives->toDate($left), $this->natives->toDate($right)];
            }
            if ($left instanceof Lambda && $right instanceof Lambda) {
                return [self::isSameFunction($left, $right), true];
            }
            if ($isEquality) {
                $isIdentity = $left instanceof Lambda || $right instanceof Lambda || $left instanceof GeneratorObj || $this->classOf($left)->isEnum();
                return $isIdentity ? [$left === $right, true] : [$left, $right];
            }
            throw new \LogicException('Objects are ordered elsewhere');
        }
        $other = $left instanceof Obj ? $right : $left;
        $object = $left instanceof Obj ? $left : $right;
        if ($other !== null && (!is_bool($other) || PHP_VERSION_ID < 80500) && $object instanceof Obj && !$object instanceof Lambda && !$object instanceof GeneratorObj && $this->classOf($object)->isEnum()) {
            return [NAN, NAN]; // a case equals nothing else, and is neither less nor more
        }
        if (is_string($other)) {
            if ($object instanceof Obj && $this->classOf($object)->getMethod('__toString') !== null) {
                return $left instanceof Obj ? [$this->toString($left), $right] : [$left, $this->toString($right)];
            }
            return $isEquality ? [true, false] : ($left instanceof Obj ? [1, 0] : [0, 1]); // the object is always greater
        }
        if ($other === null && $this->isXml($object)) {
            return [$left !== null, $right !== null]; // it is never equal to null, not even when nothing is there
        }
        if ($other === null || is_bool($other)) {
            return [$this->isTruthy($left), $this->isTruthy($right)];
        }
        if (is_array($other)) {
            return $isEquality ? [true, false] : ($left instanceof Obj ? [1, 0] : [0, 1]); // the object is always greater
        }
        if ($this->isXml($object)) {
            $number = $this->callMethod($object, 'cast_', [is_int($other) ? 'int' : 'float']);
            return $left instanceof Obj ? [$number, $right] : [$left, $number];
        }
        $this->warn('Object of class ' . ($left instanceof Obj ? $left->class : $right->class) . ' could not be converted to ' . get_debug_type($other), E_NOTICE);
        return [$left instanceof Obj ? 1 : $left, $right instanceof Obj ? 1 : $right];
    }
}
