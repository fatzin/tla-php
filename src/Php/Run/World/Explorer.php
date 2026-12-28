<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

use TlaPhp\Php\PhpSourceError;
use TlaPhp\Php\Run\AttributeRules;
use TlaPhp\Php\Run\Budget;
use TlaPhp\Php\Run\ClassDef;
use TlaPhp\Php\Run\Exited;
use TlaPhp\Php\Run\Fibers;
use TlaPhp\Php\Run\Halt;
use TlaPhp\Php\Run\Interpreter;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\Thrown;
use TlaPhp\Php\Throws;

/**
 * Runs the processes of a scenario in every order, breadth first.
 *
 * A state is the shared world and, for each process, the answers it got so far:
 * its own memory follows from them. A step is one operation of one process on
 * the world and everything the process does by itself until the next.
 */
final class Explorer
{
    private const int IDLE = -1;
    private const int DONE = -2;
    /** Columns that say little and are left out of long rows in a trace. */
    private const array TIMES = ['created_at', 'updated_at'];

    private readonly Interpreter $interpreter;
    private readonly World $world;
    private Obj $prototype;
    /** @var list<array{name: string, spec: list<mixed>}> what each process runs; workers have a null spec */
    private array $processes = [];
    /** @var list<array{spec: list<mixed>, log: list<list<mixed>>, seed: string, wait: ?Suspended, end: ?list<mixed>}> places processes can be at */
    private array $nodes = [];
    /** @var array<string, int> nodes by the node before and the answer */
    private array $nodeIds = [];
    /** @var list<array{world: array<string, mixed>, at: list<int>, jobs: array<int, array<string, mixed>>, left: array{int, int, int, int}, first: list<int>, wrote: array<int, bool|'cache'|'same'>, quiet: list<string>}> `first` are those that were given a lock and go on before anyone else, `wrote` something so far (false until its transaction is committed, 'cache' when it was only there, 'same' when it changed nothing), and `quiet` ended without that */
    private array $states = [];
    /** @var list<array{int, array{process: string, file: ?string, line: ?int, what: string, result: ?string}}|null> how each state was first reached */
    private array $from = [];
    /** @var array<int, list<array{process: string, file: ?string, line: ?int, what: string, result: ?string, changes: list<string>}>> what processes chose before their first step, by first state */
    private array $starts = [];
    /** @var list<int> */
    private array $depths = [];
    /** @var array<string, int> */
    private array $ids = [];
    /** @var array<int, list<int>> successors of each state, kept for #[Eventually] */
    private array $edges = [];
    /** With how many switches from one process to another every order was tried, when there was no time for more; -1 for none. */
    private ?int $switches = null;
    /** @var array{here: list<string>, there: list<string>}|null */
    private ?array $differences = null;
    /** @var array<string, bool> results of properties by what they depend on */
    private array $memo = [];
    /** @var list<ScenarioProperty> */
    private array $properties = [];
    /** @var array<string, int> */
    private array $exceptions = [];
    /** @var array<string, bool> whether a method or job that ended did so without an exception, in any order */
    private array $finished = [];
    /** @var array<string, array{int, string, ?string}|false> the last answer to each process that sends requests, false once one was not refused */
    private array $refused = [];
    /** Where the project says which database it has. */
    private ?string $foundDatabase = null;
    private bool $isDatabaseGiven = false;
    /** @var array<string, true> */
    private array $notes = [];
    /** @var array<string, string> the classes that #[Bind] gives, by what they stand for */
    private array $given = [];
    private bool $takesJobs = false;
    /** Whether a process asked another system for something. */
    private bool $hasCalls = false;
    private int $generated = 0;
    private int $endings = 0;
    /** @var list<array<string, mixed>> where the processes can begin */
    private array $first = [];
    /** @var array<string, array<string, array{world: array<string, mixed>, whole: array<string, true>, cache: array<string, true>}>> how they can end one after the other, by who was left out and by outcome */
    private array $serial = [];
    private ?Garbage $garbage = null;
    /** The application of a test of the project, where the request begins that the scenario is about. */
    private ?Snapshot $arranged = null;
    /** What a process has when the application has started, false when each has to start it, and null before the first one did. */
    private Snapshot|false|null $started = null;
    /** @var array<int, Paused> processes that wait in memory for the answer of the node where they are */
    private array $paused = [];
    /** @var array<string, true>|null classes of the exceptions that processes also end with one after the other */
    private ?array $serialExceptions = null;
    /** @var array<string, int> by line, the exceptions of processes that ended at the start */
    private array $startExceptions = [];
    /** @var array<string, true> the answers that say that the server failed, and those that also come one after the other */
    private array $broken = [];
    /** @var ?array<string, true> */
    private ?array $serialBroken = null;
    /** @var array<string, int> the process that has the browser with this session */
    private array $sessions = [];
    /** @var array<string, bool> by process, whether it changed something in some order */
    private array $changed = [];
    /** The first ending that no serial order has, when it is only told and not a failure. */
    private ?int $outOfOrder = null;
    /** @var array{isolation: ?string, workers: int, crashes: int, redeliveries: int, delays: list<int>, database: ?string, serial: ?bool, failures: int} */
    private array $settings = ['isolation' => null, 'workers' => 1, 'crashes' => 0, 'redeliveries' => 0, 'delays' => [], 'database' => null, 'serial' => null, 'failures' => 0];

    /**
     * @param array<string, mixed> $overrides settings given on the command line
     * @param (\Closure(string): void)|null $onProgress
     */
    public function __construct(private readonly Program $program, private readonly ClassDef $scenario, array $overrides = [], private readonly int $maxStates = 200_000, private readonly ?\Closure $onProgress = null, private ?Arrangement $arrangement = null)
    {
        Database::$notes = [];
        $this->interpreter = new Interpreter($program, new Replay([]));
        $this->interpreter->home = [$scenario->file, $scenario->node->getStartLine()];
        // Before anything else is read: any class may need one that only the scenario has.
        foreach ($scenario->node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->toString() === \TlaPhp\Php\Attribute\Bind::class && count($attribute->args) === 2) {
                    $args = $this->interpreter->natives->readAttributes([new \PhpParser\Node\AttributeGroup([$attribute])], $scenario)[0][1];
                    [$wanted, $given] = [$args['wanted'] ?? $args[0], $args['given'] ?? $args[1]];
                    if (is_string($wanted) && is_string($given) && preg_match('/^\\\\?\w+(\\\\\w+)+$/', $wanted) === 1 && preg_match('/^\\\\?\w+(\\\\\w+)*$/', $given) === 1) {
                        if ($program->replace($wanted, $given)) {
                            $this->notes["{$given} stands for {$wanted}, as #[Bind] says"] = true;
                        } else {
                            $this->given[ltrim($wanted, '\\')] = ltrim($given, '\\');
                        }
                    }
                }
            }
        }
        foreach ($this->interpreter->natives->readAttributes($scenario->node->attrGroups, $scenario) as [$name, $args]) {
            if ($name === \TlaPhp\Php\Attribute\Scenario::class) {
                foreach ($args as $key => $value) {
                    $key = is_int($key) ? array_keys($this->settings)[$key] : $key;
                    $this->settings[$key] = $value;
                }
            }
        }
        foreach ($overrides as $key => $value) {
            $this->settings[$key] = $value;
        }
        if ($this->settings['isolation'] !== null && !in_array($this->settings['isolation'], [Database::READ_COMMITTED, Database::REPEATABLE_READ, Database::SERIALIZABLE], true)) {
            throw new PhpSourceError("There is no isolation level '{$this->settings['isolation']}': use read committed, repeatable read or serializable", $scenario->file, $scenario->node->getStartLine());
        }
        $this->isDatabaseGiven = $this->settings['database'] !== null;
        [$this->settings['database'], $this->foundDatabase] = $this->settings['database'] === null ? Dialect::find($program->getRoot(), $scenario->file) : [$this->settings['database'], null];
        if (!in_array($this->settings['database'], ['mysql', 'postgres'], true)) {
            throw new PhpSourceError("There is no database '{$this->settings['database']}': use mysql or postgres", $scenario->file, $scenario->node->getStartLine());
        }
        $this->interpreter->hasFailures = $this->settings['failures'] > 0;
        $this->settings['isolation'] ??= $this->settings['database'] === 'postgres' ? Database::READ_COMMITTED : Database::REPEATABLE_READ;
        $this->world = new World($this->settings['isolation'], $this->settings['database']);
        $this->readMethods();
    }

    private function readMethods(): void
    {
        $attribute = 'TlaPhp\\Php\\Attribute\\';
        foreach ($this->scenario->methods as $method) {
            if (!$method->node instanceof \PhpParser\Node\Stmt\ClassMethod) {
                continue;
            }
            foreach ($this->interpreter->natives->readAttributes($method->node->attrGroups, $this->scenario) as [$name, $args]) {
                if ($name === "{$attribute}Process") {
                    $times = $args['times'] ?? $args[0] ?? 1;
                    for ($i = 1; $i <= $times; $i++) {
                        $this->processes[] = ['name' => $method->name . ($times > 1 ? " #{$i}" : ''), 'spec' => ['method', $method->name, $i]];
                    }
                } elseif (in_array($name, ["{$attribute}Invariant", "{$attribute}AtEnd", "{$attribute}Eventually"], true)) {
                    $kind = lcfirst(substr($name, strlen($attribute)));
                    $after = $args['after'] ?? $args[0] ?? null;
                    if ($after !== null && $this->scenario->getMethod($after) === null) {
                        throw new PhpSourceError("There is no method {$after}()", $method->file, $method->getLine());
                    }
                    $this->properties[] = new ScenarioProperty($kind, $method->name, $after, $method->file, $method->getLine());
                } elseif (str_starts_with($name, $attribute)) {
                    throw new PhpSourceError('#[' . substr($name, strlen($attribute)) . '] has no meaning in a scenario', $method->file, $method->getLine());
                }
            }
            // A property or a process without its attribute would be missed in silence.
            if ($method->node->isPublic() && $method->node->attrGroups === [] && !$method->node->isStatic() && $method->file === $this->scenario->file && !in_array($method->name, ['setUp', 'boot', '__construct'], true)
                && preg_match('/(->|::)' . $method->name . '\b|[\'"]' . $method->name . '[\'"]/', (string) file_get_contents($method->file)) !== 1) {
                $this->notes["{$method->name}() of the scenario has no attribute, and nobody calls it: it is not used"] = true;
            }
        }
        for ($i = 1; $i <= $this->settings['workers']; $i++) {
            $this->processes[] = ['name' => $this->settings['workers'] > 1 ? "worker #{$i}" : 'worker', 'spec' => ['worker']];
        }
    }

    /** The one that started the application, for the tests of a project: what they do before their request needs it only once. */
    private ?self $origin = null;

    /** Starts the application for all the tests that run() is then given. */
    public function prepare(): ?ScenarioReport
    {
        Budget::start();
        $this->garbage = new Garbage();
        try {
            $problem = $this->setUp();
            if ($problem !== null) {
                return $this->report('error', 14, "setUp() failed: {$problem[0]}", $problem[1]);
            }
            // What the application asks its database when it starts is asked once too. When that cannot be kept, each test starts it.
            $processes = $this->processes;
            $state = (clone $this)->boot($this);
            $this->processes = $processes;
            if ($this->arranged !== null) {
                $this->started = $this->arranged;
                $this->arranged = null;
                $this->world->state = $state['world'];
            }
            return null;
        } finally {
            $this->interpreter->saveKept();
            $this->garbage->stop();
        }
    }

    /** @return array<string, mixed> */
    private function boot(self $origin): array
    {
        $state = $this->runAlone('boot', null);
        $origin->arranged = $this->arranged;
        return $state;
    }

    /** @return list<string> what may make all the rest wrong, known since prepare() */
    public function getWarnings(): array
    {
        return array_values(array_filter(array_keys($this->interpreter->notes), static fn (string $note) => str_starts_with($note, 'WARNING')));
    }

    /** What prepare() started, for one test. */
    public function with(Arrangement $arrangement): self
    {
        $one = clone $this;
        $one->arrangement = $arrangement;
        $one->origin = $this;
        return $one;
    }

    public function __clone()
    {
        $this->world = clone $this->world;
    }

    public function run(): ScenarioReport
    {
        Budget::start();
        $this->garbage = new Garbage();
        try {
            return $this->explore();
        } finally {
            foreach ($this->paused as $paused) {
                $this->drop($paused);
            }
            $this->paused = [];
            if ($this->origin !== null) {
                $this->origin->started ??= $this->started;
            }
            $this->interpreter->saveKept();
            $this->garbage->stop();
        }
    }

    private function explore(): ScenarioReport
    {
        try {
            return $this->goThrough();
        } catch (PropertyThrew $threw) {
            return $this->report('error', 14, $threw->getMessage(), $threw->place, null, $threw->state);
        }
    }

    private function goThrough(): ScenarioReport
    {
        $problem = $this->origin === null ? $this->setUp() : null;
        if ($problem !== null) {
            return $this->report('error', 14, "setUp() failed: {$problem[0]}", $problem[1]);
        }
        if ($this->arrangement !== null) {
            $this->arrange($this->arrangement);
            Budget::start();
        }
        if ($this->arrangement === null && $this->world->state['queue'] === [] && array_filter($this->processes, static fn (array $process) => $process['spec'][0] === 'method') === []) {
            throw new PhpSourceError("{$this->scenario->shortName} has no #[Process] method, and setUp() put no job in the queue: nothing would run", $this->scenario->file, $this->scenario->node->getStartLine());
        }
        $first = ['world' => $this->world->state, 'at' => [], 'jobs' => [], 'left' => [$this->settings['crashes'], $this->settings['redeliveries'], 0, $this->settings['failures']], 'first' => [], 'wrote' => [], 'quiet' => []];
        $starts = [[$first, []]];
        foreach ($this->processes as $index => $process) {
            $next = [];
            foreach ($starts as [$state, $chosen]) {
                if ($process['spec'][0] === 'worker') {
                    $state['at'][$index] = self::IDLE;
                    $next[] = [$state, $chosen];
                    continue;
                }
                $node = $this->nodeIds[$process['name']] ??= $this->makeNode($process['spec'], [], $process['name'], $this->world->state['now']);
                $state['at'][$index] = $node;
                foreach ($this->settle($state, $index) as [$settled, $choices]) {
                    // What it did before anybody could come between is no step, and would not be seen.
                    $changes = $this->diff($state['world'], $settled['world']);
                    $next[] = [$settled, $choices === [] && $changes === [] ? $chosen : [...$chosen, ['process' => $process['name'], 'file' => null, 'line' => null, 'what' => 'starts', 'result' => $choices === [] ? null : implode(', ', $choices), 'changes' => $changes]]];
                }
            }
            $starts = $next;
        }
        $this->first = array_column($starts, 0);
        // Those of processes that ended before anybody could come between: no order of the others changes them.
        $this->startExceptions = $this->exceptions;
        foreach ($starts as [$state, $chosen]) {
            [$id, $isNew] = $this->add($state, null, 1);
            $this->starts[$id] ??= $chosen;
            if ($isNew && ($found = $this->judge($id)) !== null) {
                return $found;
            }
        }
        if ($this->arrangement !== null) {
            return $this->goBySwitches();
        }
        $started = microtime(true);
        for ($id = 0; isset($this->states[$id]); $id++) {
            if (count($this->states) > $this->maxStates) {
                return $this->report('incomplete', 2, "Not finished: {$this->maxStates} states were not enough to try every order. No error was found in them, which proves nothing about the rest; use fewer or shorter processes, or --max-states", null);
            }
            if ($this->isSpent()) {
                return $this->report('incomplete', 2, 'Not finished: ' . Budget::describe(count($this->states)) . '. No error was found in them, which proves nothing about the rest; use fewer or shorter processes, or raise ' . Budget::getOption(), null);
            }
            $successors = [];
            foreach ($this->expand($this->states[$id]) as [$after, $label]) {
                $this->generated++;
                [$next, $isNew] = $this->add($after, [$id, $label], $this->depths[$id] + 1);
                $successors[$next] = $next;
                if ($isNew && ($found = $this->judge($next)) !== null) {
                    return $found;
                }
            }
            if ($successors === [] && ($found = $this->judgeEnd($id)) !== null) {
                return $found;
            }
            $this->edges[$id] = array_values($successors);
            if ($this->onProgress !== null && microtime(true) - $started > 10) {
                $started = microtime(true);
                ($this->onProgress)(count($this->states) . ' states so far, ' . (count($this->states) - $id - 1) . ' to go through');
            }
        }
        return $this->judgeEventually() ?? $this->report('ok', 0, null, null);
    }

    /**
     * Tries the orders with the fewest switches from one process to another first. With large processes there may be no time for
     * every order, and most races need one or two switches only. It is no switch when a process cannot go on.
     */
    private function goBySwitches(): ScenarioReport
    {
        $steps = $known = [];
        $queues = [[]];
        foreach (array_keys($this->states) as $id) {
            $queues[0][] = [$id, null];
        }
        for ($switches = 0; isset($queues[$switches]); $switches++) {
            while ($queues[$switches] !== []) {
                [$id, $last] = array_pop($queues[$switches]);
                if (isset($known[$id][$last ?? ''])) {
                    continue;
                }
                $known[$id][$last ?? ''] = true;
                if (!isset($steps[$id])) {
                    if (count($this->states) > $this->maxStates || $this->isSpent()) {
                        $this->switches = $switches - 1;
                        $why = count($this->states) > $this->maxStates ? "{$this->maxStates} states were not enough to try every order" : Budget::describe(count($this->states));
                        return $this->report('incomplete', 2, "Not finished: {$why}", null);
                    }
                    $steps[$id] = [];
                    foreach ($this->expand($this->states[$id]) as [$after, $label]) {
                        $this->generated++;
                        [$next, $isNew] = $this->add($after, [$id, $label], $this->depths[$id] + 1);
                        $steps[$id][] = [$next, $label['process']];
                        if ($isNew && ($found = $this->judge($next)) !== null) {
                            return $found;
                        }
                    }
                    if ($steps[$id] === [] && ($found = $this->judgeEnd($id)) !== null) {
                        return $found;
                    }
                }
                $isFree = $last === null || !in_array($last, array_column($steps[$id], 1), true);
                foreach (array_reverse($steps[$id]) as [$next, $process]) {
                    $queues[$switches + (int) (!$isFree && $process !== $last)][] = [$next, $process];
                }
            }
            unset($queues[$switches]);
        }
        return $this->report('ok', 0, null, null);
    }

    /**
     * Runs a process with nobody else there, and then the jobs that it gave to the queue.
     *
     * @return array<string, mixed> where that ends
     */
    private function runAlone(string $what, ?Arrangement $arrangement): array
    {
        $this->processes = [['name' => 'the test', 'spec' => ['arrange', $what]], ['name' => 'worker', 'spec' => ['worker']]];
        $this->interpreter->isArranging = true;
        try {
            $state = ['world' => $this->world->state, 'at' => [0, self::IDLE], 'jobs' => [], 'left' => [0, 0, 0, 0], 'first' => [], 'wrote' => [], 'quiet' => []];
            $state['at'][0] = $this->makeNode(['arrange', $what], [], 'the test', $state['world']['now']);
            $state = $this->settle($state, 0)[0][0];
            while (true) {
                $end = $state['at'][0] >= 0 ? $this->nodes[$state['at'][0]]['end'] : null;
                $isDue = array_filter($state['world']['queue'], static fn (array $job) => $job['at'] <= $state['world']['now']) !== [];
                $isOver = $end !== null || $state['at'][0] === self::DONE && $state['at'][1] === self::IDLE && !$isDue;
                $problem = $end[1] ?? null;
                $steps = $isOver ? [] : $this->expand($state);
                if (!$isOver && $steps === []) {
                    $problem = 'the test waits for something that nobody does';
                }
                if (!$isOver && $this->isSpent()) {
                    $problem = 'the test did not come to its request ' . (Budget::getOption() === '--max-seconds' ? 'in ' . Budget::$seconds . ' seconds (--max-seconds)' : 'within the memory that there is');
                }
                if ($isOver || $problem !== null) {
                    if ($arrangement !== null) {
                        $arrangement->problem = $problem;
                    }
                    return $state;
                }
                $state = $steps[0][0];
            }
        } finally {
            $this->interpreter->isArranging = false;
        }
    }

    /**
     * Runs a test of the project up to the request that is wanted, and then the jobs that it gave to the queue so far, one
     * after the other as nobody else is there. The processes are that request, and begin where the test had come to.
     */
    private function arrange(Arrangement $arrangement): void
    {
        $workers = $this->processes;
        $state = $this->runAlone('test', $arrangement);
        // What it threw is no answer of a request.
        $arrangement->problem ??= $this->exceptions === [] ? null : preg_replace('/^the test: /', '', (string) array_key_first($this->exceptions));
        if ($arrangement->request === null || $this->arranged === null) {
            $arrangement->isOver = $arrangement->problem === null;
            throw new PhpSourceError($arrangement->problem ?? 'the test makes no other request that may change something', ...$arrangement->place);
        }
        $arrangement->problem = null;
        $this->exceptions = $this->finished = $this->changed = $this->refused = $this->broken = [];
        $this->hasCalls = $this->takesJobs = false;
        $this->world->state = ['records' => [], 'answers' => [], 'queue' => [], 'failed' => []] + $state['world'];
        $requests = [];
        for ($i = 1; $i <= $arrangement->times; $i++) {
            $requests[] = ['name' => "request #{$i}", 'spec' => ['request', 'request']];
        }
        $this->processes = [...$requests, ...$workers];
    }

    /** @return array{string, ?array{string, int}}|null what went wrong */
    private function setUp(): ?array
    {
        $this->interpreter->bridge = new Direct($this->world, false);
        $this->interpreter->reset();
        $this->interpreter->natives->seed = 'setUp';
        try {
            $this->prototype = $this->interpreter->guard(fn () => $this->callRuntime('setUp', [$this->interpreter->allocate($this->scenario)]));
        } catch (Thrown $thrown) {
            return [$this->describeException($thrown->object), [$thrown->object->props['file'], $thrown->object->props['line']]];
        } catch (Halt $halt) {
            return [$halt->reason, [$halt->phpFile, $halt->phpLine]];
        }
        if ($this->world->database->isOpen(0)) {
            return ['it left a transaction open', null];
        }
        $this->world->state['db'] = $this->world->database->state;
        return null;
    }

    /** @param list<mixed> $args */
    private function callRuntime(string $method, array $args): mixed
    {
        $runtime = $this->interpreter->need('TlaPhp\\Php\\Runtime');
        return $this->interpreter->call($runtime->getMethod($method) ?? throw new \LogicException($method), $args, null, $runtime);
    }

    // Processes

    /**
     * Where to say something is wrong when only the code of the framework is running: the job, or the scenario.
     *
     * @param array<mixed> $spec
     * @return array{string, int}
     */
    private function homeOf(array $spec): array
    {
        $job = $spec[0] === 'job' ? $this->interpreter->program->find($spec[1]['class'] ?? '') : null;
        $place = $job === null || $job->isStub ? $this->scenario : ($job->getMethod('handle') ?? $job);
        return [$place->file, $place instanceof ClassDef ? $place->node->getStartLine() : $place->getLine()];
    }

    /**
     * Runs a process with the answers it got until it needs another, or ends.
     *
     * @param list<mixed> $spec
     * @param list<list<mixed>> $log
     */
    private function makeNode(array $spec, array $log, string $seed, int $now): int
    {
        $interpreter = $this->interpreter;
        $this->dropGarbage();
        $interpreter->bridge = $replay = new Replay($log, $now, Fibers::areAvailable(), $this->settings['database']);
        $interpreter->reset();
        $interpreter->natives->seed = $seed;
        $interpreter->home = $this->homeOf($spec);
        $run = function () use ($spec): void {
            if ($spec[0] === 'request') {
                $this->callRuntime('request', [($this->arranged ?? throw new \LogicException())->restore($this->interpreter)]);
                return;
            }
            $scenario = $this->begin();
            if ($spec === ['arrange', 'boot']) {
                $this->arranged = Snapshot::take($scenario, [], $this->interpreter);
                return;
            }
            if ($spec[0] === 'arrange') {
                if ($this->callRuntime('arrange', [$this->arrangement?->class, $this->arrangement?->method]) === true) {
                    $this->arranged = Snapshot::take($scenario, [], $this->interpreter);
                }
                return;
            }
            $spec[0] === 'method' ? $this->callRuntime('run', [$scenario, $spec[1]]) : $this->callRuntime('work', [$scenario, $spec[1]]);
        };
        return $this->goOn(Fibers::areAvailable() ? new \Fiber($run) : $run, $replay, $spec, $log, $seed, $now);
    }

    /** Starts the application of a process or of a rule, or takes one that has started. */
    private function begin(): Obj
    {
        $interpreter = $this->interpreter;
        if ($this->started instanceof Snapshot && ($interpreter->bridge instanceof Replay ? $interpreter->bridge->skip($this->started->times) : $this->started->isAt($this->world->state['now']))) {
            return $this->started->restore($interpreter);
        }
        $scenario = Copier::copy($this->prototype, $interpreter);
        $this->callRuntime('start', [$scenario]);
        if ($this->started === null) {
            $this->started = $this->program->isWhole && $interpreter->bridge instanceof Replay && !$interpreter->bridge->isAsked && $interpreter->natives->tokens === 0 ? Snapshot::take($scenario, $interpreter->bridge->times, $interpreter) ?? false : false;
        }
        return $scenario;
    }

    /**
     * Runs a process up to its next operation, and leaves it there. Without a fiber to leave it in, it ends there, and
     * its log runs it again from the start for each of its steps: slower, and the same.
     *
     * @param \Fiber<null, null, void, null>|\Closure(): void $process
     * @param list<mixed> $spec
     * @param list<list<mixed>> $log
     */
    private function goOn(\Fiber|\Closure $process, Replay $replay, array $spec, array $log, string $seed, int $now): int
    {
        $interpreter = $this->interpreter;
        $end = ['done'];
        try {
            $interpreter->guard(static function () use ($process, $replay): void {
                if ($process instanceof \Fiber) {
                    $process->isStarted() ? $process->resume() : $process->start();
                    return;
                }
                try {
                    $process();
                } catch (\Throwable $error) {
                    if ($replay->wait === null) {
                        throw $error;
                    }
                }
            });
        } catch (Exited) {
            $end = ['done'];
        } catch (Halt $halt) {
            $end = ['halt', $halt->reason, $halt->phpFile, $halt->phpLine];
        } catch (Thrown $thrown) {
            $object = $thrown->object;
            $isBug = $object->class === 'TlaPhp\\Php\\DatabaseError' || $this->isError($object, $spec);
            $end = [$isBug ? 'error' : 'thrown', $this->describeException($object), $object->props['file'], $object->props['line']];
        }
        $interpreter->isPaused = false;
        $wait = $replay->wait;
        $id = count($this->nodes);
        // Each reading of the clock is a place of its own, for a world where it says something else.
        foreach ($replay->readings as $reading) {
            $this->nodeIds[count($this->nodes) . '|' . serialize(['ok', $now])] = count($this->nodes) + 1;
            $this->nodes[] = ['spec' => $spec, 'log' => $log, 'seed' => $seed, 'wait' => $reading, 'end' => null];
            $log[] = ['ok', $now, 'now'];
        }
        $this->nodes[] = ['spec' => $spec, 'log' => $log, 'seed' => $seed, 'wait' => $wait, 'end' => $wait === null ? $end : null];
        if ($wait !== null && $process instanceof \Fiber) {
            $paused = new Paused($process, $replay, $interpreter->leaveProcess());
            if (count($this->paused) < ($this->garbage?->isNearLimit() === true ? Paused::FEW : Paused::MOST)) {
                $this->paused[count($this->nodes) - 1] = $paused;
            } else {
                $this->drop($paused);
            }
        }
        return $id;
    }

    /** Ends a process that will not go on. PHP leaves the functions it was in, which must not touch the one that runs now. */
    private function drop(Paused $paused): void
    {
        $saved = $this->interpreter->leaveProcess();
        $this->interpreter->reset();
        $paused->end();
        $this->interpreter->enterProcess($saved);
    }

    /** Whether the time or the memory is used up, and not only by what nobody uses any more. */
    private function isSpent(): bool
    {
        if (!Budget::isSpent()) {
            return false;
        }
        $this->dropGarbage(true);
        return Budget::isSpent();
    }

    private function dropGarbage(bool $isNeeded = false): void
    {
        if ($isNeeded || $this->garbage?->isDue() === true) {
            $saved = $this->interpreter->leaveProcess();
            $this->interpreter->reset();
            $this->garbage?->collect();
            $this->interpreter->enterProcess($saved);
        }
    }

    /**
     * Whether a process ended with an Error of PHP that its method does not announce with `@throws`.
     *
     * @param list<mixed> $spec
     */
    private function isError(Obj $exception, array $spec): bool
    {
        // Messenger puts what its handlers throw into one of its own.
        while ($exception->class === 'Symfony\\Component\\Messenger\\Exception\\HandlerFailedException' && ($exception->props['previous'] ?? null) instanceof Obj) {
            $exception = $exception->props['previous'];
        }
        $method = $spec[0] === 'method' ? $this->scenario->getMethod($spec[1]) : null;
        $throws = Throws::read($method?->node->getDocComment()?->getText(), fn (string $name) => $this->program->resolveName($name, $method->file ?? $this->scenario->file));
        return $throws->judge(fn (string $name) => $this->interpreter->isInstance($exception, $name)) !== null;
    }

    private function describeException(Obj $exception): string
    {
        $message = $exception->props['message'] ?? '';
        return $exception->class . ($message === '' ? '' : ": {$message}");
    }

    /** @param list<mixed> $answer */
    private function follow(int $node, array $answer, int $now): int
    {
        $key = "{$node}|" . serialize($answer);
        if (isset($this->nodeIds[$key])) {
            return $this->nodeIds[$key];
        }
        ['spec' => $spec, 'log' => $log, 'seed' => $seed, 'wait' => $wait] = $this->nodes[$node];
        $log[] = $wait->operation === 'now' ? [...$answer, 'now'] : $answer;
        $paused = $this->paused[$node] ?? null;
        if ($paused === null) {
            return $this->nodeIds[$key] = $this->makeNode($spec, $log, $seed, $now);
        }
        unset($this->paused[$node]);
        $this->dropGarbage();
        $this->interpreter->enterProcess($paused->process);
        // Its scope would keep alive what the process lets go of from now on, so that no destructor would run.
        $paused->process = [];
        $this->interpreter->fuel = 2_000_000;
        $paused->replay->answer($answer, $now);
        return $this->nodeIds[$key] = $this->goOn($paused->fiber, $paused->replay, $spec, $log, $seed, $now);
    }

    /**
     * Does the operations of a process that happen together with its last step.
     *
     * @param array{world: array<string, mixed>, at: list<int>, jobs: array<int, array<string, mixed>>, left: array{int, int, int, int}, first: list<int>} $state
     * @param list<string> $chosen
     * @return list<array{array<string, mixed>, list<string>}> the states it can come to, each with what was chosen on the way
     */
    private function settle(array $state, int $process, array $chosen = []): array
    {
        $node = $this->nodes[$state['at'][$process]];
        if ($node['wait'] === null) {
            return [[$this->finish($state, $process), $chosen]];
        }
        $wait = $node['wait'];
        if (in_array($wait->operation, World::STEPS, true) && !$this->isOwnSession($state, $process, $wait)) {
            return [[$state, $chosen]];
        }
        $settled = [];
        foreach ($this->perform($state, $process, $wait) as $index => [$answer, $after]) {
            if ($answer[0] === 'fail' && $wait->operation === 'sql') {
                // A session that cannot be stored has to be seen.
                return [[$state, $chosen]];
            }
            $choice = $wait->operation === 'choose' ? [$wait->args[1][$index] ?? 'chooses ' . $this->describeAnswer('choose', $answer)] : [];
            array_push($settled, ...$this->settle($after, $process, [...$chosen, ...$choice]));
        }
        return $settled;
    }

    /**
     * Whether a statement of Laravel reads or writes the session of a browser that only this process has. Nobody else
     * can tell when it does, and each request has four of them: they happen together with the step before.
     *
     * @param array<string, mixed> $state
     */
    private function isOwnSession(array $state, int $process, Suspended $wait): bool
    {
        if (!$this->program->isWhole || $wait->operation !== 'sql' || isset($state['world']['db']['tx'][$process + 1])) {
            return false;
        }
        $sql = str_replace(['`', '"'], '', (string) $wait->args[0]);
        if (preg_match('/^(?:select \* from sessions where id = \? limit 1|insert into sessions \([\w, ]+, id\) values \([?, ]+\)|update sessions set [\w, =?]+ where id = \?)$/', $sql) !== 1) {
            return false;
        }
        $values = array_filter((array) $wait->args[1], is_string(...));
        $id = end($values);
        if (!isset($this->sessions[$id])) {
            if (in_array($id, array_column($state['world']['db']['tables']['sessions'] ?? [], 'id'), true)) {
                return false;
            }
            $this->sessions[$id] = $process;
        }
        return $this->sessions[$id] === $process;
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array{list<mixed>, array<string, mixed>}> each answer with the state where the process has it
     */
    private function perform(array $state, int $process, Suspended $wait): array
    {
        if ($wait->operation === 'job_release' && Lease::isKept($state['jobs'][$process] ?? null)) {
            // The one that has the job now decides what becomes of it.
            $state['jobs'][$process]['id'] = 0;
            $state['at'][$process] = $this->follow($state['at'][$process], ['ok', false], $state['world']['now']);
            return [[['ok', false], $state]];
        }
        if ($wait->operation === 'take_request' || $this->interpreter->isArranging && $wait->operation === 'choose') {
            $answer = ['ok', $wait->operation === 'choose' ? $wait->args[0][$this->arrangement?->choose(count($wait->args[0])) ?? 0] : $this->interpreter->isArranging && $this->arrangement?->takes($wait->args[0]) === true];
            $state['at'][$process] = $this->follow($state['at'][$process], $answer, $state['world']['now']);
            return [[$answer, $state]];
        }
        if ($wait->operation === 'call') {
            $this->hasCalls = true;
            return $this->call($state, $process);
        }
        $this->world->state = $state['world'];
        $this->world->database->written = 0;
        try {
            $answers = $this->world->apply($process + 1, $wait->operation, $wait->args);
        } catch (NotModelled $error) {
            throw new PhpSourceError($error->getMessage(), $wait->phpFile, $wait->phpLine);
        }
        $results = [];
        foreach ($answers as [$answer, $world]) {
            $after = $state;
            $after['world'] = $world;
            $after = $this->noteWrite($after, $state['world'], $process, $wait, $answer[0] === 'ok');
            if ($wait->operation === 'job_release' || $wait->operation === 'job_fail') {
                $after = Lease::giveUp($after, $process, $wait->operation === 'job_release');
            }
            $after['at'][$process] = $this->follow($state['at'][$process], $answer, $after['world']['now']);
            $results[] = [$answer, $after];
        }
        return $results;
    }

    /**
     * Another system is asked: every way it can go, as long as failures are left.
     *
     * @param array<string, mixed> $state
     * @return list<array{list<mixed>, array<string, mixed>}>
     */
    private function call(array $state, int $process): array
    {
        $results = [];
        foreach ($state['left'][3] > 0 ? [World::ANSWERED, World::REFUSED, World::UNANSWERED] : [World::ANSWERED] as $fate) {
            $after = $state;
            $after['left'][3] -= $fate === World::ANSWERED ? 0 : 1;
            $after['at'][$process] = $this->follow($state['at'][$process], ['ok', $fate], $state['world']['now']);
            $results[] = [['ok', $fate], $after];
        }
        return $results;
    }

    /**
     * The end of a process: its connection closes, and a worker goes back to the queue.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function finish(array $state, int $process): array
    {
        $node = $this->nodes[$state['at'][$process]];
        if (isset($state['world']['db']['tx'][$process + 1])) {
            $this->notes["{$this->getName($state, $process)} can end inside a transaction, which is rolled back"] = true;
            $state['world'] = $this->abandon($state['world'], $process);
        }
        if ($node['end'][0] === 'thrown') {
            $this->exceptions["{$this->getName($state, $process)}: {$node['end'][1]}" . (str_starts_with($node['end'][2], Program::getStubDirectory()) ? '' : ' (' . basename($node['end'][2]) . ":{$node['end'][3]})")] = 1;
        }
        if (in_array($node['end'][0], ['halt', 'error'], true)) {
            // judge() reports it, so the place it is at is kept.
            return $state;
        }
        $spec = $this->processes[$process]['spec'];
        $what = $spec[0] === 'worker' ? 'the job ' . ($state['jobs'][$process]['name'] ?? '') : "{$spec[1]}()";
        $this->finished[$what] = ($this->finished[$what] ?? false) || $node['end'][0] === 'done';
        $answers = array_filter($state['world']['answers'], static fn (array $answer) => $answer['by'] === $process + 1);
        foreach ($answers as $answer) {
            if ($answer['status'] >= 500) {
                $this->broken["{$answer['to']}: {$answer['status']} " . strtok((string) $answer['text'], ':')] = true;
            }
        }
        if ($spec[0] !== 'worker' && $answers === []) {
            $this->changed[$what] = ($this->changed[$what] ?? false) || ($state['wrote'][$process] ?? false) !== false;
        }
        if ($answers !== [] && ($this->refused[$what] ?? null) !== false) {
            $last = $answers[array_key_last($answers)];
            $this->refused[$what] = array_filter($answers, static fn (array $answer) => $answer['status'] < 400) === [] ? [$last['status'], $last['to'], $last['text']] : false;
        }
        if ($spec[0] === 'worker') {
            $state = Lease::giveUp($state, $process, false);
        } else {
            $state['world'] = World::withoutLocksOf($state['world'], $process + 1);
        }
        $state['at'][$process] = $spec[0] === 'worker' ? self::IDLE : self::DONE;
        if (($state['wrote'][$process] ?? false) === false) {
            $state = $this->letSkip($state, $process);
        } elseif ($state['wrote'][$process] !== true && array_filter($answers, static fn (array $answer) => $answer['status'] < 400) === []) {
            // It put away something for the next one, or wrote what was there already, and was refused: the next one is refused without it.
            foreach (array_keys($state['world']['answers']) as $key) {
                if ($state['world']['answers'][$key]['by'] === $process + 1) {
                    $state['world']['answers'][$key]['isRefused'] = true;
                }
            }
        }
        unset($state['jobs'][$process], $state['wrote'][$process]);
        return $state;
    }

    /**
     * @param array<string, mixed> $world
     * @return array<string, mixed>
     */
    private function abandon(array $world, int $process): array
    {
        $this->world->database->state = $world['db'];
        $this->world->database->rollBack($process + 1);
        $world['db'] = $this->world->database->state;
        return $world;
    }

    /** @param array<string, mixed> $state */
    /** @return array{file: ?string, line: ?int} none for what a framework does before or after the application's code */
    private static function placeOf(Suspended $wait): array
    {
        return str_starts_with($wait->phpFile, Program::getStubDirectory()) ? ['file' => null, 'line' => null] : ['file' => $wait->phpFile, 'line' => $wait->phpLine];
    }

    private function getName(array $state, int $process): string
    {
        $job = $state['jobs'][$process] ?? null;
        return $this->processes[$process]['name'] . ($job === null ? '' : " ({$job['name']}" . ($job['attempts'] > 1 ? ", attempt {$job['attempts']}" : '') . ')');
    }

    // Steps

    /**
     * @param array<string, mixed> $state
     * @return list<array{array<string, mixed>, array{process: string, file: ?string, line: ?int, what: string, result: ?string}}>
     */
    private function expand(array $state): array
    {
        $steps = [];
        $first = $state['first'];
        foreach ($first as $process) {
            $state['first'] = array_values(array_diff($first, [$process]));
            try {
                array_push($steps, ...$this->proceed($state, $process));
            } catch (Blocked) {
                // It waits for one that was given the lock before.
            }
        }
        if ($steps !== []) {
            return $steps;
        }
        $state['first'] = [];
        $waits = $polls = [];
        $isMoving = false;
        foreach ($state['jobs'] as $job) {
            $this->noteLease($job, $state['world']['now']);
        }
        foreach ($state['at'] as $process => $at) {
            if ($at === self::IDLE) {
                array_push($steps, ...$this->takeJob($state, $process));
                continue;
            }
            if ($at < 0 || $this->nodes[$at]['wait'] === null) {
                continue;
            }
            $poll = $this->getPoll($state, $process);
            try {
                if ($poll !== null && ($state['polls'][$process] ?? null) === $poll) {
                    // Nothing has changed since it last asked, so it would only be told the same again.
                    $polls[] = $process;
                } else {
                    foreach ($this->proceed($state, $process) as [$after, $label]) {
                        if ($poll !== null) {
                            $after['polls'][$process] = $poll;
                            ksort($after['polls']);
                        } elseif (isset($after['polls'][$process]) && ($after['at'][$process] < 0 || self::withoutNumbers($after['world']) !== self::withoutNumbers($state['world']))) {
                            unset($after['polls'][$process]);
                        }
                        $steps[] = [$after, $label];
                        $isMoving = true;
                    }
                }
            } catch (Blocked $blocked) {
                if ($blocked->state !== null && $blocked->state !== $state['world']) {
                    // It has begun: what it saw then is what it goes on with.
                    $wait = $this->nodes[$at]['wait'];
                    $steps[] = [['world' => $blocked->state] + $state, ['process' => $this->getName($state, $process), ...self::placeOf($wait), 'what' => $this->world->describe($wait->operation, $wait->args), 'result' => "waits for {$this->nameAll($state, array_keys($blocked->by))}"]];
                } else {
                    $waits[$process + 1] = $blocked;
                }
            }
            if ($state['left'][0] > 0 && $this->nodes[$at]['log'] !== []) {
                $steps[] = [$this->crash($state, $process), ['process' => $this->getName($state, $process), ...self::placeOf($this->nodes[$at]['wait']), 'what' => 'dies here', 'result' => null]];
            }
        }
        foreach ($waits as $process => $blocked) {
            $before = self::findBefore($process, $waits);
            if (isset($before[$process])) {
                $others = array_filter(array_keys($before), static fn (int $other) => $other !== $process && isset(self::findBefore($other, $waits)[$process]));
                sort($others);
                array_push($steps, ...$this->breakDeadlock($state, $process - 1, array_map(static fn (int $other) => $other - 1, $others)));
            }
        }
        $delay = $this->settings['delays'][$state['left'][2]] ?? null;
        if ($delay !== null) {
            $after = $state;
            $after['world']['now'] += $delay;
            $after['left'][2]++;
            $steps[] = [$after, ['process' => 'time', 'file' => null, 'line' => null, 'what' => "{$delay} seconds pass", 'result' => null]];
        }
        if ($polls !== []) {
            $this->notes['Whoever waits in a loop, with usleep(), asks again when something has changed, or when nobody else can go on. That it gives up because the others are slow is not tried'] = true;
        }
        if (!$isMoving && $polls !== []) {
            $after = $state;
            $after['world']['now']++;
            $after['polls'] = array_diff_key($state['polls'], array_flip($polls));
            $steps[] = [$after, ['process' => 'time', 'file' => null, 'line' => null, 'what' => '1 second passes', 'result' => null]];
        }
        $seconds = $steps === [] && $waits !== [] ? World::untilLockExpires($state['world']) : null;
        if ($seconds !== null) {
            $after = $state;
            $after['world']['now'] += $seconds;
            $steps[] = [$after, ['process' => 'time', 'file' => null, 'line' => null, 'what' => "{$seconds} seconds pass, and a lock runs out", 'result' => null]];
        }
        if ($steps === [] && $waits === [] && $state['world']['queue'] !== [] && $this->settings['workers'] > 0) {
            // Nothing can happen before the next delayed job is due.
            $after = $state;
            $seconds = min(array_column($state['world']['queue'], 'at')) - $state['world']['now'];
            $after['world']['now'] += $seconds;
            $steps[] = [$after, ['process' => 'time', 'file' => null, 'line' => null, 'what' => "{$seconds} seconds pass", 'result' => null]];
        }
        return $steps;
    }

    /**
     * What a process that waits in a loop until some time has passed sees, such as block() of a lock in the database.
     *
     * @param array<string, mixed> $state
     * @return ?list<string> the place and the world, or null when it does not wait so
     */
    private function getPoll(array $state, int $process): ?array
    {
        $node = $this->nodes[$state['at'][$process]];
        if ($node['wait']->operation !== 'sleep' || $node['wait']->args[0] !== 0) {
            return null;
        }
        // One that counts how often it asked may give up, and that has to be tried. One that looks at the clock does not, as long as it stands still.
        for ($at = count($node['log']) - 1; $at >= 0 && count($node['log']) - $at < 40; $at--) {
            if (($node['log'][$at][2] ?? null) === 'now') {
                return ["{$node['wait']->phpFile}:{$node['wait']->phpLine}", md5(serialize(self::withoutNumbers($state['world'])))];
            }
        }
        return null;
    }

    /**
     * An insert that is ignored uses up a number, which nobody sees.
     *
     * @param array<string, mixed> $world
     * @return array<string, mixed>
     */
    private static function withoutNumbers(array $world): array
    {
        unset($world['db']['next'], $world['db']['row']);
        return $world;
    }

    /** @param array<string, mixed> $job */
    private function noteLease(array $job, int $now): void
    {
        $this->takesJobs = true;
        foreach (Lease::warn($job, $now, $this->settings['workers']) as $note) {
            $this->notes[$note] = true;
        }
    }

    /**
     * The next step of a process.
     *
     * @param array<string, mixed> $state
     * @return list<array{array<string, mixed>, array<string, mixed>}>
     * @throws Blocked
     */
    private function proceed(array $state, int $process): array
    {
        $wait = $this->nodes[$state['at'][$process]]['wait'];
        $label = ['process' => $this->getName($state, $process), ...self::placeOf($wait), 'what' => null, 'result' => null];
        $steps = [];
        if ($wait->operation === 'sleep' && isset($state['jobs'][$process])) {
            $this->noteLease($state['jobs'][$process], $state['world']['now'] + $wait->args[0]);
            if (Lease::isAsleep($state['jobs'][$process])) {
                // Its time has passed already.
                $state['jobs'][$process] = Lease::sleep($state['jobs'][$process], false);
                $state['at'][$process] = $this->follow($state['at'][$process], ['ok', null], $state['world']['now']);
                foreach ($this->settle($state, $process) as [$settled, $chosen]) {
                    $steps[] = [$settled, ['what' => 'wakes up', 'result' => $this->withEnd(null, $chosen, $settled, $process)] + $label];
                }
                return $steps;
            }
            if (Lease::isOver($state['jobs'][$process], $state['world']['now'] + $wait->args[0])) {
                // Another worker can get the job before this one wakes up.
                $state['world']['now'] += $wait->args[0];
                $state['jobs'][$process] = Lease::sleep($state['jobs'][$process], true);
                return [[$state, ['what' => $this->world->describe($wait->operation, $wait->args)] + $label]];
            }
        }
        foreach ($this->perform($state, $process, $wait) as [$answer, $after]) {
            $label['what'] ??= $this->world->describe($wait->operation, $wait->args);
            foreach ($this->settle($after, $process) as [$settled, $chosen]) {
                $steps[] = [$settled, ['result' => $this->withEnd($this->describeAnswer($wait->operation, $answer, $wait->args), $chosen, $settled, $process)] + $label];
            }
        }
        return $steps;
    }

    /**
     * @param array<string, mixed> $state
     * @param list<int> $processes counted from 1, as the database does
     */
    private function nameAll(array $state, array $processes): string
    {
        return implode(' and ', array_map(fn (int $process) => $this->getName($state, $process - 1), $processes));
    }

    /**
     * Those that a process waits for, and that they wait for, and so on: itself too when they form a cycle.
     *
     * @param array<int, Blocked> $waits
     * @return array<int, true>
     */
    private static function findBefore(int $process, array $waits): array
    {
        $found = [];
        $queue = array_keys($waits[$process]->by);
        while ($queue !== []) {
            $next = array_pop($queue);
            if (!isset($found[$next])) {
                $found[$next] = true;
                array_push($queue, ...array_keys(isset($waits[$next]) ? $waits[$next]->by : []));
            }
        }
        return $found;
    }

    /**
     * The database ends the transaction of one of those that wait for each other. Its locks go to the others, which
     * are already waiting, before it can ask for them again.
     *
     * @param array<string, mixed> $state
     * @param list<int> $others
     * @return list<array{array<string, mixed>, array<string, mixed>}>
     */
    private function breakDeadlock(array $state, int $process, array $others): array
    {
        $wait = $this->nodes[$state['at'][$process]]['wait'];
        $after = $state;
        $this->world->database->state = $state['world']['db'];
        $failure = $this->world->database->endForDeadlock($process + 1);
        $after['world']['db'] = $this->world->database->state;
        if (($after['wrote'][$process] ?? null) === false) {
            unset($after['wrote'][$process]);
        }
        $answer = ['fail', $failure->kind, $failure->getMessage(), $failure->sqlState];
        $after['at'][$process] = $this->follow($state['at'][$process], $answer, $after['world']['now']);
        $after['first'] = $others;
        $this->notes['Processes can reach a deadlock in the database, which ends one of their transactions'] = true;
        $label = ['process' => $this->getName($state, $process), ...self::placeOf($wait), 'what' => $this->world->describe($wait->operation, $wait->args)];
        return array_map(fn (array $end) => [$end[0], $label + ['result' => $this->withEnd('deadlock: its transaction was rolled back', $end[1], $end[0], $process)]], $this->settle($after, $process));
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array{array<string, mixed>, array<string, mixed>}>
     */
    private function takeJob(array $state, int $process): array
    {
        $steps = [];
        foreach ($state['world']['queue'] as $index => $entry) {
            if ($entry['at'] > $state['world']['now']) {
                continue;
            }
            foreach ($state['left'][1] > 0 ? [false, true] : [false] as $isRepeated) {
                $after = $state;
                array_splice($after['world']['queue'], $index, 1);
                if ($isRepeated) {
                    $after['left'][1]--;
                    $after['world']['queue'][] = Lease::repeat($state, $entry);
                }
                array_push($steps, ...$this->start($after, $process, $entry, $isRepeated ? ', which will deliver it again' : ''));
            }
            break;
        }
        foreach ($state['jobs'] as $other => $job) {
            if (Lease::isOver($job, $state['world']['now'])) {
                $after = $state;
                $after['jobs'][$other] = Lease::lose($job);
                array_push($steps, ...$this->start($after, $process, Lease::repeat($state, $job), ", as {$this->getName($state, $other)} had it for more than {$job['lease']['seconds']} s"));
            }
        }
        return $steps;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $entry
     * @return list<array{array<string, mixed>, array<string, mixed>}>
     */
    private function start(array $state, int $process, array $entry, string $how): array
    {
        $state['jobs'][$process] = Lease::begin($entry, $state['world']['now']);
        ksort($state['jobs']);
        $seed = "job {$entry['id']}/{$entry['delivery']}";
        $state['at'][$process] = $this->nodeIds["{$seed}/{$entry['attempts']}" . serialize($entry['job'])] ??= $this->makeNode(['job', $entry['job'] + ['attempts' => $entry['attempts'], 'entry' => $entry]], [], $seed, $state['world']['now']);
        $label = ['process' => $this->processes[$process]['name'], 'file' => null, 'line' => null, 'what' => "takes {$entry['name']} from the queue{$how}" . ($entry['attempts'] > 1 ? " (attempt {$entry['attempts']})" : '')];
        $steps = [];
        foreach ($this->settle($state, $process) as [$settled, $chosen]) {
            $steps[] = [$settled, $label + ['result' => $this->withEnd(null, $chosen, $settled, $process)]];
        }
        return $steps;
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function crash(array $state, int $process): array
    {
        $state['left'][0]--;
        unset($state['wrote'][$process]);
        $state['world'] = World::withoutLocksOf($this->abandon($state['world'], $process), $process + 1);
        if (isset($state['jobs'][$process])) {
            // Nobody confirmed the job, so the queue gives it to another worker, once it finds out.
            $job = $state['jobs'][$process];
            unset($state['jobs'][$process]);
            if (!Lease::isLost($job)) {
                $state['world']['queue'][] = Lease::repeat($state, $job, Lease::end($job) ?? $state['world']['now']);
            }
            $state['at'][$process] = self::IDLE;
        } else {
            $state['at'][$process] = self::DONE;
        }
        return $state;
    }

    /**
     * @param list<mixed> $answer
     * @param array<mixed> $args
     */
    private function describeAnswer(string $operation, array $answer, array $args = []): ?string
    {
        if ($answer[0] === 'fail') {
            return $answer[2];
        }
        $value = $answer[1];
        if ($operation === 'call') {
            return [World::ANSWERED => null, World::REFUSED => 'fails: it never gets there', World::UNANSWERED => 'fails: it gets there and is done, and the answer is lost'][$value];
        }
        if ($operation === 'job_release') {
            return $value === false ? 'nothing, as another worker has it' : null;
        }
        if (is_array($value) && isset($value['ids'])) {
            return $value['ids'] === [] ? 'nothing was inserted' : (array_filter($value['ids']) === [] ? null : 'id ' . implode(', ', $value['ids']));
        }
        if (($operation === 'statement' || $operation === 'sql') && is_int($value)) {
            if ($value === 0 && ($args[0]['kind'] ?? null) === 'update' && !$this->world->database instanceof PostgresDatabase) {
                return '0 rows changed'; // MySQL does not count a row that had these values already
            }
            return $value === 1 ? '1 row' : "{$value} rows";
        }
        if ($value === null) {
            return $operation === 'cache_get' ? 'nothing' : null;
        }
        if ($operation === 'push' || $operation === 'cache_put') {
            return null;
        }
        $text = is_array($value) && array_is_list($value) && ($operation === 'statement' || $operation === 'sql')
            ? ($value === [] ? 'no rows' : implode('; ', array_map(self::describeRow(...), array_slice($value, 0, 4))) . (count($value) > 4 ? '; ...' : ''))
            : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return strlen($text) > 300 ? substr($text, 0, 297) . '...' : $text;
    }

    /** @param array<string, mixed> $row */
    private static function describeRow(array $row): string
    {
        $parts = [];
        $isWide = count($row) > Describe::WIDE;
        foreach ($row as $column => $value) {
            if (in_array($column, self::TIMES, true) && count($row) > 3 || $isWide && ($value === null || $value === '' || $value === false)) {
                continue;
            }
            $parts[] = explode("\0", (string) $column)[0] . ' ' . (is_string($value) ? "'" . (strlen($value) > 40 ? substr($value, 0, 37) . '...' : $value) . "'" : json_encode($value));
        }
        return implode(', ', $parts) . ($isWide ? ' ...' : '');
    }

    /**
     * The result of a step, with what was chosen after it, and what became of its process if it was its last.
     *
     * @param list<string> $chosen
     * @param array<string, mixed> $after
     */
    private function withEnd(?string $result, array $chosen, array $after, int $process): ?string
    {
        if ($chosen !== []) {
            $result = ($result === null ? '' : "{$result}, then ") . implode(', ', $chosen);
        }
        $at = $after['at'][$process];
        if ($at >= 0 && $this->nodes[$at]['wait'] !== null) {
            return $result;
        }
        // finish() keeps the place of a process that failed.
        $end = $at >= 0 ? 'fails' : 'ends';
        return $result === null ? $end : "{$result}, and {$end}";
    }

    // States

    /**
     * @param array<string, mixed> $state
     * @param array{int, array<string, mixed>}|null $from
     * @return array{int, bool} its number and whether it is new
     */
    private function add(array $state, ?array $from, int $depth): array
    {
        $key = md5(serialize($state), true);
        if (isset($this->ids[$key])) {
            return [$this->ids[$key], false];
        }
        $id = count($this->states);
        $this->ids[$key] = $id;
        $this->states[] = $state;
        $this->from[] = $from;
        $this->depths[] = $depth;
        return [$id, true];
    }

    /** Checks a new state. */
    private function judge(int $id): ?ScenarioReport
    {
        foreach ($this->states[$id]['at'] as $process => $at) {
            $end = $at >= 0 ? $this->nodes[$at]['end'] : null;
            if ($end !== null) {
                $name = $this->getName($this->states[$id], $process);
                return $this->report('error', 14, "{$name} fails: {$end[1]}", [$end[2], $end[3]], null, $id);
            }
        }
        foreach ($this->properties as $property) {
            if ($property->kind === 'invariant' && !$this->holds($property->method, $id)) {
                return $this->violation($property, "Invariant violated: {$property->getLabel($this->scenario->shortName)}", $id);
            }
        }
        return null;
    }

    private function judgeEnd(int $id): ?ScenarioReport
    {
        $this->endings++;
        foreach ($this->states[$id]['at'] as $process => $at) {
            $wait = $at >= 0 ? $this->nodes[$at]['wait'] : null;
            if ($wait !== null) {
                $what = $this->world->describe($wait->operation, $wait->args);
                return $this->report('violation', 11, "Everything stops: {$this->getName($this->states[$id], $process)} waits for ever at `{$what}`", [$wait->phpFile, $wait->phpLine], null, $id);
            }
        }
        foreach ($this->properties as $property) {
            if ($property->kind === 'atEnd' && !$this->holds($property->method, $id)) {
                return $this->violation($property, "Not true when everything has finished: {$this->scenario->shortName}::{$property->method}()", $id);
            }
        }
        return $this->settings['serial'] === false ? null : $this->judgeOrder($id);
    }

    // Serial orders

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function isChanged(array $before, array $after): bool
    {
        return $before['db']['tables'] !== $after['db']['tables'] || $before['records'] !== $after['records'] || $before['queue'] !== $after['queue'] || $before['failed'] !== $after['failed']
            || ($before['cache'] !== $after['cache'] && self::withoutLocks($before['cache']) !== self::withoutLocks($after['cache']));
    }

    /**
     * Notes that a process wrote something for others, also when what was there is the same: the second of two that lose an update
     * writes what the first did.
     *
     * @param array<string, mixed> $state after the step
     * @param array<string, mixed> $before the world before it
     * @return array<string, mixed>
     */
    private function noteWrite(array $state, array $before, int $process, Suspended $wait, bool $isDone): array
    {
        $known = $state['wrote'][$process] ?? null;
        if ($known === true) {
            return $state;
        }
        $isOpen = isset($state['world']['db']['tx'][$process + 1]);
        if (self::isChanged($before, $state['world']) || in_array($wait->operation, ['cache_put', 'redis', 'file'], true)) {
            $new = str_starts_with($wait->operation, 'cache_') ? 'cache' : true;
        } elseif ($isDone && $this->world->database->written > 0) {
            $new = $isOpen ? false : 'same';
        } elseif ($known === false && !$isOpen) {
            $isBack = $wait->operation === 'rollback' || ($wait->operation === 'sql' && preg_match('/^\s*rollback/i', (string) $wait->args[0]) === 1) || (is_array($wait->args[0] ?? null) && ($wait->args[0]['kind'] ?? null) === 'rollback');
            $new = $isDone && !$isBack ? 'same' : null;
        } else {
            $new = $known;
        }
        if (is_string($known)) {
            $new = $new === true ? true : ($new === false || $known === 'same' ? 'same' : $new);
        }
        if ($new === null) {
            unset($state['wrote'][$process]);
        } else {
            $state['wrote'][$process] = $new;
            ksort($state['wrote']);
        }
        return $state;
    }

    /**
     * @param array<string, mixed> $cache
     * @return array<string, mixed>
     */
    private static function withoutLocks(array $cache): array
    {
        return array_filter($cache, static fn (int|string $key) => !str_starts_with((string) $key, 'lock:'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * One that wrote nothing, as it gave up or was refused, may as well not have come.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function letSkip(array $state, int $process): array
    {
        $answers = array_filter($state['world']['answers'], static fn (array $answer) => $answer['by'] === $process + 1);
        if (array_filter($answers, static fn (array $answer) => $answer['status'] < 400) !== []) {
            // It was told that all went well, and something should be there because of it.
            return $state;
        }
        foreach (array_keys($answers) as $key) {
            $state['world']['answers'][$key]['isRefused'] = true;
        }
        $state['quiet'][] = $state['jobs'][$process]['name'] ?? $this->processes[$process]['name'];
        sort($state['quiet']);
        return $state;
    }

    /** Whether another ending is a failure, and not only worth a note. */
    private function isOrderAsked(): bool
    {
        return $this->settings['serial'] ?? $this->properties === [];
    }

    /** Checks that an ending is one that the processes also have when each waits for the one before to finish. */
    private function judgeOrder(int $id): ?ScenarioReport
    {
        if ($this->outOfOrder !== null) {
            return null;
        }
        $state = $this->states[$id];
        $outcome = Outcome::write($state['world'], $this->first[0]['world'], $this->world->database->schema);
        $cache = Outcome::writeCache($state['world'], $this->first[0]['world'], $this->world->database->schema);
        $whole = Outcome::write($state['world'], $this->first[0]['world'], $this->world->database->schema, withRefusals: true);
        $strange = [];
        foreach ($state['quiet'] === [] ? [[]] : [[], $state['quiet']] as $skipped) {
            $endings = $this->findSerialEndings($skipped);
            if ($endings === null) {
                return $this->isOrderAsked() ? $this->report('incomplete', 2, 'Not finished: there are too many orders to know whether the processes end as they do one after the other. Use fewer or shorter processes, or raise --max-states or ' . Budget::getOption(), null) : null;
            }
            if (!isset($endings[$outcome])) {
                // Who was refused may have written something small here, such as when its token was last used, which the other one did there.
                $outcome = array_key_first(array_filter($endings, static fn (array $ending) => isset($ending['whole'][$whole]))) ?? $outcome;
            }
            if (isset($endings[$outcome]) && array_diff_key($cache, $endings[$outcome]['cache']) === []) {
                return null;
            }
            $strange = isset($endings[$outcome]) ? array_diff_key($cache, $endings[$outcome]['cache']) : [];
        }
        if (!$this->isOrderAsked()) {
            // The scenario says itself what must be true.
            $this->outOfOrder = $id;
            return null;
        }
        $ways = [];
        foreach ($strange === [] ? array_slice($endings, 0, 3) : [$endings[$outcome]] as $ending) {
            $ways[] = [...$this->diff($this->first[0]['world'], $ending['world']), ...array_values(Outcome::writeCache($ending['world'], $this->first[0]['world'], $this->world->database->schema))];
        }
        $this->differences = self::compareEndings([...$this->diff($this->first[0]['world'], $state['world']), ...array_values($cache)], $ways);
        return $this->report('violation', 12, 'They got in each other\'s way: one after the other, in whatever order, they never ' . ($strange === [] ? 'end like this' : 'leave this: ' . implode('; ', $strange)), $this->arrangement->place ?? [$this->scenario->file, $this->scenario->node->getStartLine()], 'the same as one after the other', $id, [], $ways);
    }

    /**
     * What is only in this ending, and what is only in the one of the others that is most like it. The numbers of rows make no difference.
     *
     * @param list<string> $here
     * @param list<list<string>> $ways
     * @return array{here: list<string>, there: list<string>}|null
     */
    private static function compareEndings(array $here, array $ways): ?array
    {
        $best = null;
        foreach ($ways as $there) {
            $only = $here;
            $missing = [];
            foreach ($there as $line) {
                $found = array_filter($only, static fn (string $one) => self::withoutIds($one) === self::withoutIds($line));
                if ($found === []) {
                    $missing[] = $line;
                } else {
                    unset($only[array_key_first($found)]);
                }
            }
            if ($best === null || count($only) + count($missing) < count($best['here']) + count($best['there'])) {
                $best = ['here' => array_values($only), 'there' => $missing];
            }
        }
        return $best;
    }

    private static function withoutIds(string $line): string
    {
        return (string) preg_replace(['/^(cache: [^=]*\(random\)[^=]*) = .*$/s', '/\bid \d+/', '/(?<=[\w}]) \d+: /', '/\d{4}-\d\d-\d\d[ T][\d:.]+Z?/'], ['$1', 'id #', ' #: ', '#'], $line);
    }

    /**
     * Every way in which the processes can end when none starts before another has finished or died. Jobs count as processes.
     *
     * @param list<string> $skipped names of those that may be left out, each as many times as it is there
     * @return array<string, array{world: array<string, mixed>, whole: array<string, true>, cache: array<string, true>}>|null by outcome, or null when there are too many orders
     */
    private function findSerialEndings(array $skipped): ?array
    {
        $key = implode('|', $skipped);
        if (isset($this->serial[$key])) {
            return $this->serial[$key];
        }
        // What is only seen here, such as an exception because somebody was left out, is not to be told.
        $told = [$this->exceptions, $this->finished, $this->notes, $this->broken, $this->changed];
        $this->exceptions = $this->broken = [];
        $queue = [];
        foreach ($this->first as $state) {
            $choices = [[$state, $skipped]];
            foreach ($this->processes as $index => $process) {
                foreach ($choices as [$some, $left]) {
                    $at = array_search($process['name'], $left, true);
                    if ($at !== false && $some['at'][$index] >= 0) {
                        $some['at'][$index] = self::DONE;
                        unset($left[$at]);
                        $choices[] = [$some, $left];
                    }
                }
            }
            foreach ($choices as [$some, $left]) {
                $queue[] = [$some, null, array_values($left)];
            }
        }
        $seen = $endings = [];
        for ($i = 0; isset($queue[$i]); $i++) {
            if ($i > $this->maxStates || $this->isSpent()) {
                [$this->exceptions, $this->finished, $this->notes, $this->broken, $this->changed] = $told;
                $this->notes['Whether the processes end as they do one after the other was not checked: there are too many orders'] = true;
                return $this->serial[$key] = null;
            }
            [$state, $active, $left] = $queue[$i];
            unset($queue[$i]);
            $next = [];
            $masked = $state;
            foreach ($active === null ? [] : array_keys($state['at']) as $index) {
                $masked['at'][$index] = $index === $active ? $state['at'][$index] : self::DONE;
            }
            // Several workers may begin with any of the jobs, and not only with the first.
            $turns = [$masked];
            for ($n = 1; $active === null && $this->settings['workers'] > 1 && isset($masked['world']['queue'][$n]); $n++) {
                $turn = $masked;
                [$job] = array_splice($turn['world']['queue'], $n, 1);
                array_unshift($turn['world']['queue'], $job);
                $turns[] = $turn;
            }
            foreach (array_merge(...array_map($this->expand(...), $turns)) as [$after]) {
                $moved = $active;
                foreach ($masked['at'] as $index => $at) {
                    $moved = $after['at'][$index] !== $at ? $index : $moved;
                }
                if ($active !== null) {
                    $after['at'] = array_replace($state['at'], [$active => $after['at'][$active]]);
                }
                $next[] = [$after, $moved !== null && $after['at'][$moved] >= 0 ? $moved : null, $left];
            }
            foreach ($active === null ? $state['world']['queue'] : [] as $index => $entry) {
                $at = array_search($entry['name'], $left, true);
                if ($at !== false) {
                    $after = $state;
                    array_splice($after['world']['queue'], $index, 1);
                    $next[] = [$after, null, array_values(array_diff_key($left, [$at => true]))];
                }
            }
            if ($next === [] && array_filter($state['at'], static fn (int $at) => $at >= 0) === []) {
                $outcome = Outcome::write($state['world'], $this->first[0]['world'], $this->world->database->schema);
                $endings[$outcome]['world'] ??= $state['world'];
                $endings[$outcome]['whole'][Outcome::write($state['world'], $this->first[0]['world'], $this->world->database->schema, withRefusals: true)] = true;
                $endings[$outcome]['cache'] = ($endings[$outcome]['cache'] ?? []) + array_fill_keys(array_keys(Outcome::writeCache($state['world'], $this->first[0]['world'], $this->world->database->schema)), true);
            }
            foreach ($next as $one) {
                // Who changed something makes no difference here once it has ended. Before that it does: one that was refused and changed nothing is not told.
                $one[0]['wrote'] = $one[1] === null ? [] : array_intersect_key($one[0]['wrote'], [$one[1] => true]);
                $one[0]['quiet'] = [];
                $hash = md5(serialize($one), true);
                if (!isset($seen[$hash])) {
                    $seen[$hash] = true;
                    $queue[] = $one;
                }
            }
        }
        if ($skipped === []) {
            $this->serialExceptions = array_fill_keys(array_map(self::classOf(...), array_keys($this->startExceptions + $this->exceptions)), true);
            $this->serialBroken = $this->broken;
        }
        [$this->exceptions, $this->finished, $this->notes, $this->broken, $this->changed] = $told;
        return $this->serial[$key] = $endings;
    }

    /** The class in a line of the exceptions, which begins with the name of the process. */
    private static function classOf(string $line): string
    {
        return preg_match('/^.*?: ([\w\\\\]+)/', $line, $match) === 1 ? $match[1] : $line;
    }

    private function noteExceptions(): void
    {
        $only = $this->serialExceptions === null ? [] : array_diff_key(array_fill_keys(array_map(self::classOf(...), array_keys($this->exceptions)), true), $this->serialExceptions);
        if ($only !== []) {
            $this->notes['Only when they overlap, and never one after the other, processes end with ' . implode(', ', array_keys($only)) . ': whoever gets it sees an error for something that would have worked, or would have had a proper answer. Catch it, or try again'] = true;
        }
    }

    /** What answered with an error of the server only because another came in between. */
    private function noteBroken(): void
    {
        $only = $this->serialBroken === null ? [] : array_keys(array_diff_key($this->broken, $this->serialBroken));
        if ($only !== []) {
            $this->notes['Only when they overlap, and never one after the other, a request fails: ' . implode('; ', $only) . '. Whoever sent it sees an error for something that would have worked, or would have had a proper answer'] = true;
        }
    }

    private function judgeEventually(): ?ScenarioReport
    {
        foreach ($this->properties as $property) {
            if ($property->kind !== 'eventually') {
                continue;
            }
            // The states from which it can stay false for ever, or until the end.
            $isBad = [];
            $before = [];
            $open = [];
            $queue = [];
            foreach ($this->states as $id => $_) {
                $isBad[$id] = !$this->holds($property->method, $id);
                foreach ($this->edges[$id] as $next) {
                    $before[$next][] = $id;
                }
            }
            foreach ($this->states as $id => $_) {
                $open[$id] = count(array_filter($this->edges[$id], static fn (int $next) => $isBad[$next]));
                if ($isBad[$id] && $open[$id] === 0 && $this->edges[$id] !== []) {
                    $queue[] = $id;
                }
            }
            while ($queue !== []) {
                $id = array_pop($queue);
                if (!$isBad[$id]) {
                    continue;
                }
                $isBad[$id] = false;
                foreach ($before[$id] ?? [] as $previous) {
                    if ($isBad[$previous] && --$open[$previous] === 0) {
                        $queue[] = $previous;
                    }
                }
            }
            foreach ($this->states as $id => $_) {
                $isStart = $property->after === null ? $this->from[$id] === null : $this->holds($property->after, $id);
                if (!$isStart || !$isBad[$id]) {
                    continue;
                }
                $path = [$id];
                $seen = [$id => true];
                for ($at = $id; ($next = array_values(array_filter($this->edges[$at], static fn (int $next) => $isBad[$next]))) !== [] && !isset($seen[$next[0]]); $at = $next[0]) {
                    $path[] = $next[0];
                    $seen[$next[0]] = true;
                }
                $problem = $next === [] ? 'never became true' : 'may stay false for ever';
                return $this->violation($property, "Temporal property violated, it {$problem}: {$property->getLabel($this->scenario->shortName)}", $id, array_slice($path, 1));
            }
        }
        return null;
    }

    private function holds(string $method, int $id): bool
    {
        $world = $this->states[$id]['world'];
        $key = "{$method}|" . md5(serialize([$world['db']['tables'], $world['cache'], $world['queue'], $world['failed'], $world['records'], $world['answers'], $world['now']]), true);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $this->world->state = $world;
        $this->world->state['db']['tx'] = $this->world->state['db']['locks'] = [];
        $this->interpreter->bridge = new Direct($this->world, true);
        $this->interpreter->reset();
        $function = $this->scenario->getMethod($method) ?? throw new \LogicException($method);
        try {
            $value = $this->interpreter->guard(fn () => $this->callRuntime('run', [$this->begin(), $method]));
        } catch (Thrown $thrown) {
            throw new PropertyThrew("{$method}() threw " . $this->describeException($thrown->object), [$thrown->object->props['file'], $thrown->object->props['line']], $id);
        } catch (Halt $halt) {
            throw new PhpSourceError("In {$method}(): {$halt->reason}", $halt->phpFile, $halt->phpLine);
        }
        if (!is_bool($value)) {
            throw new PhpSourceError("{$method}() must return true or false", $function->file, $function->getLine());
        }
        return $this->memo[$key] = $value;
    }

    // Reports

    /** @param list<int> $rest states after $id, for a temporal property */
    private function violation(ScenarioProperty $property, string $problem, int $id, array $rest = []): ScenarioReport
    {
        return $this->report('violation', $property->kind === 'eventually' ? 13 : 12, $problem, [$property->file, $property->line], $property->getLabel($this->scenario->shortName), $id, $rest);
    }

    /**
     * @param array{string, int}|null $place
     * @param list<int> $rest
     * @param list<list<string>> $ways what the processes change one after the other, for each way to end
     */
    private function report(string $status, int $exitCode, ?string $problem, ?array $place, ?string $violated = null, ?int $id = null, array $rest = [], array $ways = []): ScenarioReport
    {
        if ($status === 'ok') {
            $this->noteExceptions();
            $this->noteBroken();
            foreach (array_keys($this->changed, false, true) as $what) {
                $this->notes["{$what} changed nothing, in any order. If it should have, setUp() may not have given it anything to do, and nothing here says that its work is right"] = true;
            }
        }
        if ($status === 'ok' && $this->outOfOrder !== null) {
            $this->notes['WARNING: what the scenario checks holds, but in some order the processes end as they never do one after the other, so something may be lost or done twice. --serial shows how'] = true;
        }
        $trace = [];
        if ($id !== null) {
            $path = [];
            for ($at = $id; $at !== null; $at = $this->from[$at][0] ?? null) {
                array_unshift($path, $at);
            }
            $path = [...$path, ...$rest];
            foreach ($path as $index => $at) {
                if ($index === 0) {
                    $trace = $this->starts[$at] ?? [];
                    continue;
                }
                $before = $this->states[$path[$index - 1]];
                $label = ($this->from[$at][0] ?? null) === $path[$index - 1] ? $this->from[$at][1] : $this->findLabel($path[$index - 1], $at);
                $trace[] = $label + ['changes' => $this->diff($before['world'], $this->states[$at]['world'])];
            }
        }
        $told = $this->notes + $this->interpreter->notes + Database::$notes;
        if ($this->program->isWhole && $status === 'ok') {
            // Whoever tries a fix, or takes a lock away, has to know whether that is what ran.
            foreach (array_filter($this->given, static fn (string $given) => array_filter(array_keys($told), static fn (string $note) => str_starts_with($note, "{$given} is used instead of ")) === []) as $wanted => $given) {
                $told["Nobody asked the application for {$wanted}, so {$given} of #[Bind] was not used"] = true;
            }
        }
        $notes = AttributeRules::join(array_keys($told));
        $settings = ['serial' => $this->isOrderAsked()] + $this->settings;
        $where = match (true) {
            $this->foundDatabase !== null => ", as {$this->foundDatabase} says",
            $this->isDatabaseGiven => '',
            default => ' (nothing in the project names another: --database postgres does)',
        };
        $notes[] = 'Database: ' . ($settings['database'] === 'postgres' ? 'PostgreSQL' : 'MySQL') . "{$where}, {$settings['isolation']} " . ($settings['isolation'] === Database::REPEATABLE_READ && $settings['database'] === 'mysql' ? '(its default; --isolation read-committed tries what many servers are set to). ' : '(--isolation changes it). ')
            . ($settings['crashes'] > 0 ? "Up to {$settings['crashes']} processes may die half-way." : 'No process dies half-way (--crashes 1 tries that).')
            . ($settings['redeliveries'] > 0 ? " Up to {$settings['redeliveries']} jobs are delivered twice." : ' The queue delivers each job once (--redeliveries 1 tries twice).')
            . match (true) {
                $settings['failures'] > 0 && !$this->hasCalls => ' Nobody called another system, so no failure of one was tried.',
                $settings['failures'] === 1 => ' One call to another system may fail, before or after it did its work.',
                $settings['failures'] > 0 => " Up to {$settings['failures']} calls to other systems may fail, before or after these did their work.",
                $this->hasCalls => ' No call to another system fails (--failures 1 tries that).',
                default => '',
            }
            . ($this->takesJobs && $this->settings['workers'] === 1 ? ' One worker takes the jobs (#[Scenario(workers: 2)] has two).' : '');
        $depth = $this->depths === [] ? 0 : max($this->depths);
        return new ScenarioReport($this->arrangement === null ? $this->scenario->name : "{$this->arrangement->class}::{$this->arrangement->method}", $this->arrangement->place[0] ?? $this->scenario->file, $status, $exitCode, $problem, $place, $violated, $trace, $this->properties, $this->exceptions, $notes, $settings, count($this->states), $this->generated, $depth, $this->endings, $status === 'ok' ? array_keys(array_filter($this->finished, static fn (bool $isFinished) => !$isFinished)) : [], $ways, $status === 'ok' ? array_filter($this->refused) : [], $status === 'ok' && $this->changed !== [] && !in_array(true, $this->changed, true) && in_array(true, $this->finished, true) && array_diff_key($this->finished, $this->changed) === [], $this->switches, $this->differences);
    }

    /** @return array<string, mixed> */
    private function findLabel(int $from, int $to): array
    {
        foreach ($this->expand($this->states[$from]) as [$after, $label]) {
            if ($this->ids[md5(serialize($after), true)] === $to) {
                return $label;
            }
        }
        throw new \LogicException('The step is not there any more');
    }

    /**
     * What a step changed for others to see.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after['db']['tables'] as $table => $rows) {
            $old = $before['db']['tables'][$table] ?? [];
            $id = $this->world->database->schema[$table]['id'] ?? null;
            $table = TemporaryTables::show($table);
            foreach ($rows as $key => $row) {
                $name = $table . ($id === null || !isset($row[$id]) ? '' : " {$row[$id]}");
                if (!isset($old[$key])) {
                    $changes[] = "{$table}: + " . self::describeRow($row);
                } elseif ($old[$key] !== $row) {
                    foreach ($row as $column => $value) {
                        if (($old[$key][$column] ?? null) !== $value) {
                            $changes[] = "{$name}: {$column} " . json_encode($old[$key][$column] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ' -> ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }
                    }
                }
            }
            foreach (array_diff_key($old, $rows) as $row) {
                $changes[] = "{$table}: - " . self::describeRow($row);
            }
        }
        // They are in the order of the processes, so a new one may be in the middle.
        $had = array_count_values(array_column($before['answers'], 'by'));
        $new = array_filter($after['answers'], static function (array $answer) use (&$had): bool {
            $had[$answer['by']] ??= 0;
            return $had[$answer['by']]-- <= 0;
        });
        foreach ($new as $answer) {
            $changes[] = "{$answer['to']}: {$answer['status']}" . (($answer['text'] ?? '') === '' ? '' : " {$answer['text']}");
        }
        foreach ($after['records'] as $list => $values) {
            foreach (array_slice($values, count($before['records'][$list] ?? [])) as $value) {
                $changes[] = "{$list}: + " . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        return $changes;
    }
}
