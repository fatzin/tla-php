<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Check\Liveness\Branch;
use TlaPhp\Check\Liveness\CycleFinder;
use TlaPhp\Check\Liveness\Formula;
use TlaPhp\Check\Liveness\Product;
use TlaPhp\Check\Liveness\StateGraph;
use TlaPhp\Check\Liveness\Translator;
use TlaPhp\Cli\Application;
use TlaPhp\Error\TlaAssertionError;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaEvaluationError;
use TlaPhp\Eval\BundledOverrides;
use TlaPhp\Eval\Coverage;
use TlaPhp\Eval\DefinedOperator;
use TlaPhp\Eval\EntryOperator;
use TlaPhp\Eval\Evaluator;
use TlaPhp\Eval\Levels;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Scope;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Extents;
use TlaPhp\Syntax\Span;
use TlaPhp\Value\BoolValue;
use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\IntValue;
use TlaPhp\Value\ModelValue;
use TlaPhp\Value\RecordValue;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\StringValue;
use TlaPhp\Value\TupleValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * Explicit-state model checking of safety, as TLC does it: breadth-first
 * search from the initial states, checking invariants, action properties and
 * deadlock, and printing the shortest behavior that leads to a violation.
 *
 * States are identified by a 128-bit hash of their canonical form (TLC uses a
 * 64-bit fingerprint). Only the hashes and the parent of each state are kept;
 * a trace is rebuilt by generating the states again, as TLC does.
 */
final class ModelChecker
{
    /** Seconds between progress reports, as TLC's one minute. */
    private const PROGRESS_INTERVAL = 60.0;
    /** Kinds of events of an expansion; see expand. */
    private const SUCCESSOR = 0;
    private const FATAL = 1;
    /** The step that changes nothing, always allowed; only when checking liveness. */
    private const STUTTER = 2;
    /** How many states `A \cdot B` went through, which TLC counts as generated. */
    private const INTERMEDIATE = 3;
    /** What the worker evaluated up to this state, for -coverage. */
    private const COUNTS = 4;
    /** A batch of queued states goes to the workers only if each gets this many. */
    private const MIN_BATCH_PER_WORKER = 50;
    private const MAX_BATCH = 200000;
    /** The version of TLC that this one follows, for specifications that ask for a recent one. */
    private const array REVISION = [
        'timestamp' => 1797387693, 'date' => '2026-12-16T02:21:33.585Z', 'count' => 9126, 'tag' => '7c00e6c', 'calver' => '2026.12.16.022133',
    ];

    private readonly Evaluator $evaluator;
    private readonly StateGenerator $generator;
    private readonly Levels $levels;
    /** @var list<string> */
    private readonly array $variables;
    /** @var list<array{Expr, Scope, array<string, mixed>}> conjuncts of the initial predicate */
    private array $init = [];
    /** @var list<Action> */
    private array $actions = [];
    /** @var list<array{string, Expr, Scope, array<string, mixed>}> */
    private array $invariants = [];
    /** @var list<array{string, Expr, Scope, array<string, mixed>}> */
    private array $impliedInits = [];
    /** @var list<array{string, Expr, Scope, array<string, mixed>}> */
    private array $impliedActions = [];
    /** @var list<array{string, Expr, Scope}> */
    private array $constraints = [];
    /** @var list<array{string, Expr, Scope}> */
    private array $actionConstraints = [];
    /** @var array{Expr, Scope}|null */
    private ?array $view = null;
    /** @var array{Expr, Scope}|null what traces show instead of the variables */
    private ?array $alias = null;
    /** @var list<array{string, Expr, Scope}> what must hold once the search is over */
    private array $postconditions = [];
    private readonly Translator $translator;
    /** @var list<array{Expr, Scope, array<string, mixed>}> the temporal conjuncts of the specification other than [][Next]_v */
    private array $assumedFormulas = [];
    /** @var list<Formula> the fairness conditions, and any other temporal formula, of the specification */
    private array $assumed = [];
    /** @var list<array{string, Formula}> the negation of each temporal property */
    private array $denied = [];
    /** The states and steps found, when there are temporal properties to check. */
    private ?StateGraph $graph = null;
    /** @var list<array<string, Value>> the permutations of SYMMETRY, as maps from model value names */
    private array $symmetry = [];
    /** The same, when states can be compared without building the permuted ones. */
    private ?Symmetry $symmetryKeys = null;
    private readonly bool $checkDeadlock;
    /** No INIT, NEXT or SPECIFICATION: TLC only evaluates the ASSUMEs. */
    private bool $constantOnly = false;

    /** The distinct states found. */
    private StateSet $states;
    /** @var \SplQueue<array{array<string, Value>|string, string, int, string|null}> state (serialized when a worker found it), fingerprint, level, values of the state predicates */
    private \SplQueue $queue;
    private int $generated = 0;
    private int $depth = 0;
    /** Level of the state being explored, for TLCGet("level"). */
    private int $level = 0;
    /** The action that made the state being examined, for TLCGet("action"); null for an initial state. */
    private ?Action $action = null;
    /**
     * The behavior being simulated: its states, how each came about, and its action.
     *
     * @var list<array{array<string, Value>, string, Action|null}>
     */
    private array $behavior = [];
    /** How many behaviors were simulated. */
    private int $traces = 0;
    /** @var array{0: list<Value>, 1: list<Action|null>, 2: int|null} the reported trace, for CounterExample: states, the action before each, and where a cycle goes back to */
    private array $counterExample = [[], [], null];
    /** @var list<array<string, Value>> its states without what ALIAS makes of them */
    private array $plainTrace = [];
    private float $start = 0.0;
    /** @var list<string> */
    private array $warnings = [];
    private readonly Messages $messages;
    /** @var list<int> exit codes of the violations that -continue went past */
    private array $errors = [];
    /** @var array<string, string> what the search depends on, for checkpoints */
    private array $signature = [];
    /** Whether a checkpoint was written. */
    private bool $isSaved = false;
    /** Where the constraint is that the last state examined does not satisfy. */
    private string $excludedBy = '';
    /** @var array<string, true> fingerprints of the states outside the constraints that -dump wrote */
    private array $excluded = [];
    /** Whether every state was checked, or the search ended for another reason. */
    private bool $isComplete = true;
    /** Whether the time ran out before every state was looked at. */
    private bool $isCutShort = false;
    /** With -dfid: the successors of the state just merged, as [state, fingerprint]. */
    private ?array $successors = null;

    /** How many processes expand states; see explore. */
    private int $workers;
    /** @var list<resource> sockets to the workers, once started */
    private array $sockets = [];
    /** @var list<int> */
    private array $pids = [];
    /** Fingerprints found since the workers last heard, 16 bytes each. */
    private string $newFingerprints = '';

    /** @var array<int, string> how messages name each temporal predicate */
    private array $predicateNames = [];
    /** Counts what is evaluated, with -coverage. */
    private readonly ?Coverage $coverage;
    /** The number of this worker; null in the process that merges. */
    private ?int $worker = null;
    /** @var array<int, array{array<int, int>, array<int, int>}> by worker, its numbers of the frames and slots of Coverage */
    private array $known = [];
    /** @var list<array{int, int}> the slots that count the states of each action: generated and distinct */
    private array $actionSlots = [];
    /** @var array<string, array<string, true>> the hashes of the values that each variable took, with -coverage */
    private array $valuesTaken = [];

    /**
     * @param \Closure(string): void $output receives each line of the report
     * @param int $workers processes that expand states, as TLC's -workers; the
     *   result is the same with any number
     */
    public function __construct(private readonly Model $model, \Closure $output, ?bool $checkDeadlock = null, int $workers = 1, private readonly ?Simulation $simulation = null, private readonly CheckOptions $options = new CheckOptions())
    {
        $this->workers = function_exists('pcntl_fork') && $simulation === null ? max(1, $workers) : 1;
        $this->messages = new Messages($output, $options->isTool, $options->hasWarnings);
        SetValue::$maxSize = $options->maxSetSize;
        Values::$isTerse = $options->isTerse;
        StateCodec::readsFiles($options->recovered !== null);
        $this->evaluator = $model->evaluator;
        $this->coverage = $this->evaluator->coverage = $options->coverage === null ? null : new Coverage();
        $this->generator = new StateGenerator($this->evaluator, count($model->getVariables()));
        $this->levels = new Levels($this->evaluator);
        $this->translator = new Translator($this->evaluator, $this->levels);
        $this->variables = $model->getVariables();
        $this->queue = new \SplQueue();
        $this->states = new StateSet();
        $config = $model->config ?? throw new TlaConfigError('TLC needs a configuration file (Spec.cfg) naming the specification or INIT and NEXT');
        $this->checkDeadlock = $checkDeadlock ?? $config->checkDeadlock ?? true;
        $this->evaluator->enabled = function (Expr $action, Scope $scope, array $locals): bool {
            $state = $this->evaluator->state ?? [];
            $next = $this->evaluator->next;
            try {
                return $this->generator->isEnabled($action, $scope, $locals, $state);
            } finally {
                $this->evaluator->setStates($state, $next);
            }
        };
        $this->evaluator->statistics = $this->statistic(...);
        $this->processSpecification();
        $this->processProperties();
        $this->processOptions();
        if ($this->coverage !== null) {
            foreach ($this->actions as $action) {
                $root = $this->coverage->root(CoverageReport::root('next', $action->expr));
                $this->actionSlots[] = [$this->coverage->slotOf($root, Coverage::TAKEN), $this->coverage->slotOf($root, Coverage::OTHER)];
            }
        }
    }

    public function run(): CheckResult
    {
        $this->start = microtime(true);
        if ($this->options->checkpointInterval !== null || $this->options->recovered !== null) {
            $this->signature = $this->signature();
        }
        foreach ($this->warnings as $warning) {
            $this->messages->warning(Messages::GENERAL, $warning);
        }
        $this->model->checkAssumptions();
        if ($this->constantOnly) {
            $this->messages->info(Messages::SUCCESS, 'Model checking completed. No error has been found.');
            return $this->finish(0);
        }
        $exitCode = 0;
        try {
            $this->options->dump?->open();
            if ($this->options->recovered !== null) {
                $this->recover($this->options->recovered);
            } else {
                $this->messages->info(Messages::COMPUTING_INITIAL, 'Computing initial states...');
                $this->computeInitialStates();
                $distinct = count($this->states);
                $this->messages->info($this->generated === $distinct ? Messages::INITIAL_COMPUTED : Messages::INITIAL_COMPUTED_REPEATED, $this->generated === $distinct
                    ? "Finished computing initial states: {$distinct} distinct state" . ($distinct === 1 ? '' : 's') . ' generated.'
                    : "Finished computing initial states: {$this->generated} state" . ($this->generated === 1 ? '' : 's') . " generated, with {$distinct} of them distinct.");
            }
            if ($this->simulation !== null) {
                $exitCode = $this->simulate($this->simulation);
            } else {
                try {
                    $this->options->maxDepth === null ? $this->explore() : $this->deepen($this->options->maxDepth);
                } finally {
                    $this->stopWorkers();
                }
                if ($this->graph !== null && !$this->evaluator->isStopRequested) {
                    if ($this->options->checkpointInterval !== null) {
                        // Looking for cycles may take long too.
                        $this->saveCheckpoint();
                    }
                    $this->messages->info(Messages::CHECKING_TEMPORAL, 'Checking temporal properties for the complete state space with ' . count($this->graph->values) . ' distinct states.');
                    $exitCode = $this->checkTemporalProperties($this->graph);
                }
            }
        } catch (Violation $violation) {
            $this->report($violation);
            $exitCode = $violation->exitCode;
        } finally {
            $this->options->dump?->close();
        }
        // TLC exits with 0 after -continue, whatever it found.
        $exitCode = $this->errors[0] ?? $exitCode;
        $isMet = $this->checkPostconditions();
        $this->writeTraceFiles();
        $this->writeTraceSpecification();
        if ($exitCode === 0 && !$isMet) {
            $exitCode = 10;
        }
        if ($exitCode === 0 && $this->isCutShort) {
            $exitCode = 2;
        }
        if ($this->errors !== []) {
            $count = count($this->errors);
            $this->messages->error(Messages::GENERAL, 'The search went on after ' . ($count === 1 ? 'this error.' : "{$count} errors, printed above."));
        } elseif ($exitCode === 0 && $this->simulation === null && $this->isComplete) {
            $this->messages->info(Messages::SUCCESS, 'Model checking completed. No error has been found.');
        }
        if ($exitCode === 0 && !$this->evaluator->isStopRequested && ($this->isSaved || $this->options->recovered !== null)) {
            // After an error it stays: -recover finds it again, with other options for the trace.
            Checkpoint::remove($this->options->checkpointDirectory);
        }
        return $this->finish($exitCode);
    }

    private function report(Violation $violation): void
    {
        foreach ($violation->messages as $message) {
            $this->messages->error(Messages::codeOf($violation->exitCode, $message), $message);
        }
        $this->printTrace($violation);
    }

    /** Stops the search, or with -continue prints the violation and goes on. */
    private function violate(Violation $violation): void
    {
        if (!$this->options->isContinuing) {
            throw $violation;
        }
        $this->report($violation);
        $this->errors[] = $violation->exitCode;
    }

    /** Evaluates POSTCONDITION, whether or not an error was found, as TLC does. */
    private function checkPostconditions(): bool
    {
        $areMet = true;
        foreach ($this->postconditions as [$name, $expr, $scope]) {
            $this->level = 0;
            $this->action = null;
            $this->evaluator->setStates(null);
            try {
                if ($this->evaluator->evaluateBool($expr, $scope)) {
                    continue;
                }
                $this->messages->error(Messages::POSTCONDITION_FALSE, "Postcondition {$name} at {$expr->span} is false.");
            } catch (TlaEvaluationError|TlaAssertionError $error) {
                $this->messages->error(Messages::POSTCONDITION_FAILED, "Evaluating postcondition {$name} failed.\n" . $error->getMessage());
            }
            $areMet = false;
        }
        return $areMet;
    }

    /** The files of -dumpTrace, when there is a trace. */
    private function writeTraceSpecification(): void
    {
        $directory = $this->options->traceSpecification;
        $config = $this->model->config;
        if ($directory === null || $config === null || $this->plainTrace === []) {
            return;
        }
        $root = $this->model->module->name;
        $name = "{$root}_TTrace_" . time();
        $path = rtrim($directory, '/') . "/{$name}.tla";
        $text = TraceSpecification::write($name, $root, $this->plainTrace, $this->counterExample[2], $config, array_fill_keys(array_keys($this->model->root->entries), true));
        if (@file_put_contents($path, $text) === false) {
            $this->messages->error(Messages::GENERAL, "Cannot write {$path}, the specification of the trace (-generateSpecTE).");
            return;
        }
        $this->messages->info(Messages::GENERAL, "Trace exploration spec path: {$path}");
    }

    private function writeTraceFiles(): void
    {
        if ($this->options->traceFiles === [] || $this->counterExample[0] === []) {
            return;
        }
        $trace = $this->describeCounterExample(withEnds: true);
        foreach ($this->options->traceFiles as [$format, $path]) {
            $text = $format === 'json'
                ? BundledOverrides::toJson(new RecordValue(['counterexample' => $trace, 'vars' => Values::makeSet(array_map(static fn (string $name) => new StringValue($name), $this->namesInTrace()))]))
                : '---- MODULE ' . basename($path, '.tla') . " ----\nLOCAL INSTANCE TLC\n\nCounterExample == \n\t" . Values::format($trace) . "\n\n====";
            if (@file_put_contents($path, $text) === false) {
                $this->messages->error(Messages::GENERAL, "Cannot write {$path}, the file for the trace (-dumpTrace).");
                continue;
            }
            $this->messages->info(Messages::GENERAL, "The trace of the error is in {$path}");
        }
    }

    /** @return list<string> the variables, or the fields of ALIAS, that the states of the trace have */
    private function namesInTrace(): array
    {
        $names = [];
        foreach ($this->counterExample[0] as $state) {
            $names += $state instanceof RecordValue ? array_fill_keys(array_keys($state->fields), true) : [];
        }
        return array_map(strval(...), array_keys($names));
    }

    // The search

    private function computeInitialStates(): void
    {
        $this->level = 0;
        try {
            $this->evaluator->randomness->enter('init');
            if ($this->coverage !== null) {
                // Any but `off`: initStates goes on to the frame of each conjunct.
                $this->coverage->frame = $this->coverage->root('init');
            }
            $this->generator->initStates($this->init, function (array $partial): void {
                $this->generated++;
                $this->depth = 1;
                $this->evaluator->writeWhenSlow();
                $random = $this->evaluator->randomness->enter("check init {$this->generated}");
                $state = $this->complete($partial)
                    ?? throw new Violation(255, ["State is not completely specified by the initial predicate:\n" . $this->formatState($partial)], null);
                $this->level = 1;
                $inModel = $this->satisfiesConstraints($state, null);
                $seen = false;
                $fingerprint = '';
                if ($inModel) {
                    $fingerprint = $this->fingerprint($state);
                    $seen = $this->states->has($fingerprint);
                    if (!$seen) {
                        $this->states->add($fingerprint);
                        $values = $this->graph === null ? null : $this->evaluateStatePredicates($state);
                        $this->graph?->addState($values, isInitial: true);
                        $this->queue->enqueue([$state, $fingerprint, 1, $values]);
                        $this->options->dump?->addInitialState($fingerprint, $this->describeForDump($state));
                        if ($this->coverage !== null) {
                            $this->addValuesTaken($this->hashValues($state));
                        }
                    }
                }
                if (!$seen) {
                    $this->checkInitialState($state);
                }
                $this->level = 0;
                $this->evaluator->randomness->leave($random);
            });
        } catch (TlaEvaluationError|TlaAssertionError $error) {
            throw new Violation($error->getExitCode(), [$error->getMessage()], null);
        } finally {
            if ($this->coverage !== null) {
                $this->coverage->frame = $this->coverage->off;
            }
        }
        if ($this->generated === 0) {
            $this->messages->warning(Messages::NO_INITIAL_STATE, 'No state satisfies the initial predicate, so nothing was checked.');
        }
    }

    /** @param array<string, Value> $state */
    private function checkInitialState(array $state): void
    {
        foreach ($this->invariants as [$name, $expr, $scope, $locals]) {
            if (!$this->holds('invariant', $name, $expr, $scope, $locals, $state, null)) {
                $this->violate(new Violation(12, ["Invariant {$name} is violated by the initial state:\n" . $this->showInitialState($state)], null));
                break;
            }
        }
        // TLC does not check these when it simulates: the initial predicate is then often any state.
        foreach ($this->simulation === null ? $this->impliedInits : [] as [$name, $expr, $scope, $locals]) {
            if (!$this->holds('property', $name, $expr, $scope, $locals, $state, null)) {
                $this->violate(new Violation(13, ["Property {$name} is violated by the initial state:\n" . $this->showInitialState($state)], null));
                break;
            }
        }
    }

    /**
     * Breadth-first search. Each state's successors are first expanded into
     * events (see expand), then merged into the search in queue order (see
     * merge). With several workers, a batch of queued states is expanded in
     * forked processes; merging in queue order makes the result, counts and
     * trace those of one worker.
     */
    private function explore(): void
    {
        $explored = 0;
        $checked = 0;
        $isHinted = false;
        $reported = $covered = $saved = microtime(true);
        while (!$this->queue->isEmpty() && !$this->evaluator->isStopRequested) {
            if ($this->options->maxSeconds !== null && microtime(true) - $this->start > $this->options->maxSeconds) {
                $this->isCutShort = $this->evaluator->isStopRequested = true;
                break;
            }
            $isTime = $explored - $checked >= 256 && ($checked = $explored) > 0;
            if ($isTime && $this->options->checkpointInterval !== null && microtime(true) - $saved >= $this->options->checkpointInterval) {
                $this->saveCheckpoint();
                $saved = microtime(true);
            }
            if ($isTime && microtime(true) - $reported >= self::PROGRESS_INTERVAL) {
                $reported = microtime(true);
                $this->reportProgress();
                if (!$isHinted && $this->constraints === []) {
                    $this->messages->info(Messages::GENERAL, 'If a variable can grow without a bound this never ends: limit it with a CONSTRAINT in the configuration.');
                }
                $isHinted = true;
                if ($this->coverage !== null && $reported - $covered >= 60 * $this->options->coverage) {
                    $covered = $reported;
                    $this->reportCoverage();
                }
            }
            $batch = $this->workers > 1 ? min($this->queue->count(), self::MAX_BATCH) : 1;
            if ($batch >= self::MIN_BATCH_PER_WORKER * $this->workers) {
                $expansions = $this->expandInWorkers($batch);
                if ($expansions !== null) {
                    foreach ($expansions as $events) {
                        [, $fingerprint, $level] = $this->queue->dequeue();
                        $this->merge($events, $fingerprint, $level);
                    }
                    $explored += $batch;
                    continue;
                }
            }
            [$state, $fingerprint, $level, $values] = $this->queue->dequeue();
            $this->merge($this->expand(self::decode($state), $fingerprint, $level, $values, false), $fingerprint, $level);
            $explored++;
        }
    }

    // Checkpoints

    /**
     * What the states found depend on. A search cannot go on when any of this is
     * another. The number of workers and how errors are shown change nothing.
     *
     * @return array<string, string>
     */
    private function signature(): array
    {
        $signature = ['the version of TLA-PHP' => Application::VERSION . ' ' . self::REVISION['tag']];
        foreach ($this->model->getLoader()->getModules() as $name => $module) {
            $signature["module {$name}"] = (string) @hash_file('xxh128', $module->span->file);
        }
        return $signature + [
            'the configuration' => hash('xxh128', json_encode($this->model->config, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            'the option -deadlock' => $this->checkDeadlock ? '' : 'on',
            'the option -inv' => json_encode($this->options->invariants, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'the option -invlevel' => (string) $this->options->invariantLevel,
            'the option -lncheck' => $this->options->checksLiveness ? '' : 'off',
            'the option -maxSetSize' => (string) $this->options->maxSetSize,
            'the option -loadTrace' => $this->options->loadedTrace === null ? '' : (string) @hash_file('xxh128', $this->options->loadedTrace),
            'the option -continue' => $this->options->isContinuing ? 'on' : '',
            'the option -coverage' => $this->options->coverage === null ? '' : 'on',
        ];
    }

    private function saveCheckpoint(): void
    {
        $directory = $this->options->checkpointDirectory;
        $this->messages->info(Messages::CHECKPOINT_STARTED, "Checkpointing of run {$directory}");
        try {
            $isWritten = Checkpoint::write($directory, $this->evaluator->randomness->seed, $this->signature, $this->export());
            $why = 'cannot write there';
        } catch (\Exception $error) {
            // A lazy value without a form of its own.
            $isWritten = false;
            $why = $error->getMessage();
        }
        if (!$isWritten) {
            $this->messages->warning(Messages::GENERAL, "No checkpoint in {$directory}: {$why}. The search goes on.");
            return;
        }
        $this->isSaved = true;
        $this->messages->info(Messages::CHECKPOINT_WRITTEN, 'Checkpointing completed at (' . date('Y-m-d H:i:s') . "). To go on from here: -recover {$directory}");
    }

    /** @return iterable<string, mixed> the records of a checkpoint, for recover */
    private function export(): iterable
    {
        [$states, $actions, $back] = $this->counterExample;
        yield 'N' => [
            'generated' => $this->generated,
            'depth' => $this->depth,
            'seconds' => microtime(true) - $this->start,
            'errors' => $this->errors,
            'registers' => StateCodec::encode($this->evaluator->registers),
            'trace' => [StateCodec::encode($states), array_map(fn (?Action $action) => $action === null ? null : (int) array_search($action, $this->actions, true), $actions), $back],
        ];
        foreach ($this->states->export() as $part) {
            yield 'S' => $part;
        }
        $items = [];
        foreach ($this->queue as [$state, $fingerprint, $level, $values]) {
            $items[] = [is_string($state) ? $state : StateCodec::encode($state), $fingerprint, $level, $values];
            if (count($items) === 1000) {
                yield 'Q' => $items;
                $items = [];
            }
        }
        yield 'Q' => $items;
        foreach ($this->graph?->export() ?? [] as $part) {
            yield 'G' => $part;
        }
        if ($this->coverage !== null) {
            $this->coverage->add($this->coverage->take());
            yield 'C' => [$this->coverage->describe(), $this->coverage->totals, array_map(static fn (array $hashes) => implode('', array_keys($hashes)), $this->valuesTaken)];
        }
    }

    private function recover(Checkpoint $checkpoint): void
    {
        $differences = $checkpoint->differences($this->signature);
        if ($differences !== []) {
            throw new TlaConfigError("Cannot go on from the checkpoint in {$checkpoint->directory}: " . implode(', ', $differences) . (count($differences) === 1 ? ' is' : ' are') . ' not as in that run. Check without -recover, from the start.');
        }
        $this->messages->info(Messages::RECOVERING, "Starting recovery from checkpoint {$checkpoint->directory}");
        foreach ($checkpoint->read() as [$kind, $value]) {
            switch ($kind) {
                case 'N':
                    $this->generated = $value['generated'];
                    $this->depth = $value['depth'];
                    $this->start -= $value['seconds'];
                    $this->errors = $value['errors'];
                    $this->evaluator->registers = StateCodec::decode($value['registers']);
                    [$states, $actions, $back] = $value['trace'];
                    $this->counterExample = [array_values(StateCodec::decode($states)), array_map(fn (?int $index) => $index === null ? null : $this->actions[$index], $actions), $back];
                    break;
                case 'S':
                    $this->states->restore($value);
                    break;
                case 'Q':
                    foreach ($value as $item) {
                        $this->queue->enqueue($item);
                    }
                    break;
                case 'G':
                    $this->graph?->restore($value);
                    break;
                case 'C':
                    [$described, $totals, $valuesTaken] = $value;
                    $known = [[], []];
                    $this->coverage->read($described, $known);
                    foreach ($totals as $slot => $count) {
                        $this->coverage->add([$known[1][$slot] ?? $slot => $count]);
                    }
                    foreach ($valuesTaken as $variable => $hashes) {
                        $this->valuesTaken[$variable] = $hashes === '' ? [] : array_fill_keys(str_split($hashes, 8), true);
                    }
            }
        }
        $this->messages->info(Messages::RECOVERED, 'Recovery completed. ' . count($this->states) . " states examined. {$this->queue->count()} states on queue.");
    }

    private function reportProgress(): void
    {
        $this->messages->info(Messages::PROGRESS, "Progress({$this->depth}) at " . date('Y-m-d H:i:s') . ": {$this->generated} states generated, "
            . count($this->states) . " distinct states found, {$this->queue->count()} states left on queue.");
    }

    /**
     * The depth-first search of -dfid: follows each behavior to 2 states, then
     * to 3, and so on. A violation is thus found at the end of a shortest
     * behavior, as in explore. A state is expanded again in each round, unless
     * nothing below it is left to see, so more states are generated.
     */
    private function deepen(int $max): void
    {
        $initial = [];
        foreach ($this->queue as [$state, $fingerprint]) {
            $initial[] = [$state, $fingerprint];
        }
        $this->queue = new \SplQueue();
        /** @var array<int, true> $expanded states expanded in some round, by number */
        $expanded = [];
        /** @var array<int, true> $done those with nothing left below */
        $done = [];
        for ($round = 2; $round <= $max && count($expanded) < count($this->states) && !$this->evaluator->isStopRequested; $round++) {
            $this->messages->info(Messages::PROGRESS_DEPTH_FIRST, "Starting level {$round}: {$this->generated} states generated, " . count($this->states) . ' distinct states found.');
            /** @var array<int, int> $depths how early each state was met in this round */
            $depths = [];
            // Each entry: states to visit, the last first, and the number of the state they follow.
            $stack = [[array_reverse($initial), null, true]];
            while ($stack !== [] && !$this->evaluator->isStopRequested) {
                $top = count($stack) - 1;
                if ($stack[$top][0] === []) {
                    [, $number, $isDone] = array_pop($stack);
                    if ($number !== null && $isDone) {
                        $done[$number] = true;
                    }
                    if ($top > 0) {
                        $stack[$top - 1][2] = $stack[$top - 1][2] && $isDone;
                    }
                    continue;
                }
                [$state, $fingerprint] = array_pop($stack[$top][0]);
                $number = $this->states->find($fingerprint);
                if (isset($done[$number])) {
                    continue;
                }
                $level = $top + 1;
                if ($level >= $round || ($depths[$number] ?? PHP_INT_MAX) <= $level) {
                    $stack[$top][2] = false;
                    continue;
                }
                $depths[$number] = $level;
                $this->successors = [];
                $this->merge($this->expand($state, $fingerprint, $level, null, false), $fingerprint, $level);
                $expanded[$number] = true;
                $stack[] = [array_reverse($this->successors), $number, true];
            }
        }
        $this->isComplete = count($expanded) === count($this->states);
        if (!$this->isComplete && !$this->evaluator->isStopRequested) {
            $this->messages->info(Messages::GENERAL, "No error in the behaviors of at most {$max} states (-dfid). Longer ones were not checked.");
        }
    }

    /**
     * Expands the first `$count` queued states in the workers, each taking a
     * contiguous slice. Returns the events of each state in queue order, or
     * null when a worker failed: the caller then does the work itself, which
     * reports any error as one worker would, and goes on with one worker.
     *
     * @return list<list<array<int, mixed>>>|null
     */
    private function expandInWorkers(int $count): ?array
    {
        if ($this->sockets === [] && !$this->startWorkers()) {
            return null;
        }
        $size = intdiv($count + count($this->sockets) - 1, count($this->sockets));
        $slices = array_fill(0, count($this->sockets), []);
        $index = 0;
        foreach ($this->queue as [$state, $fingerprint, $level, $values]) {
            if ($index >= $count) {
                break;
            }
            $slices[intdiv($index++, $size)][] = [is_string($state) ? $state : StateCodec::encode($state), $fingerprint, $level, $values];
        }
        $seen = $this->newFingerprints;
        $this->newFingerprints = '';
        $sent = 0;
        foreach ($this->sockets as $worker => $socket) {
            // Every worker hears of the new fingerprints, even with nothing to expand.
            if (!self::send($socket, serialize([$seen, $slices[$worker]]))) {
                break;
            }
            $sent++;
        }
        $expansions = [];
        $failed = $sent < count($this->sockets);
        foreach ($this->sockets as $worker => $socket) {
            if ($worker >= $sent) {
                break;
            }
            $reply = self::receive($socket);
            $part = $reply === null ? false : unserialize($reply);
            if (!is_array($part)) {
                $failed = true;
                continue;
            }
            if ($this->coverage !== null) {
                $this->known[$worker] ??= [[], []];
                $this->coverage->read(array_pop($part), $this->known[$worker]);
            }
            array_push($expansions, ...$part);
        }
        if ($failed) {
            $this->stopWorkers();
            $this->workers = 1;
            return null;
        }
        return $expansions;
    }

    /** Forks the workers; they know the states seen so far and learn the next ones with each batch. */
    private function startWorkers(): bool
    {
        for ($worker = 0; $worker < $this->workers; $worker++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                break;
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                fclose($pair[0]);
                fclose($pair[1]);
                break;
            }
            if ($pid === 0) {
                fclose($pair[0]);
                foreach ($this->sockets as $socket) {
                    fclose($socket);
                }
                $this->worker = $worker;
                $this->runWorker($pair[1]);
            }
            fclose($pair[1]);
            $this->sockets[] = $pair[0];
            $this->pids[] = $pid;
        }
        if (count($this->sockets) < 2) {
            $this->stopWorkers();
            $this->workers = 1;
            return false;
        }
        return true;
    }

    private function stopWorkers(): void
    {
        foreach ($this->sockets as $socket) {
            fclose($socket);
        }
        foreach ($this->pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $this->sockets = [];
        $this->pids = [];
        $this->newFingerprints = '';
        $this->known = [];
    }

    /**
     * In a worker: answers batches until the parent closes the socket. A
     * batch is the fingerprints seen since the last one and states to expand.
     *
     * @param resource $socket
     */
    private function runWorker($socket): never
    {
        try {
            $this->coverage?->take();
            $described = $this->coverage?->size();
            while (($request = self::receive($socket)) !== null) {
                [$seen, $items] = unserialize($request);
                foreach (str_split($seen, 16) as $fingerprint) {
                    if ($fingerprint !== '' && !$this->states->has($fingerprint)) {
                        $this->states->add($fingerprint);
                    }
                }
                $expansions = [];
                foreach ($items as [$state, $fingerprint, $level, $values]) {
                    $expansions[] = $this->expand(StateCodec::decode($state), $fingerprint, $level, $values, true);
                    if ($this->coverage !== null && (count($expansions) === count($items) || self::mayStop(end($expansions)))) {
                        // Only here, as the counts of many states are the size of those of one.
                        array_unshift($expansions[count($expansions) - 1], [self::COUNTS, $this->coverage->take(), $this->worker]);
                    }
                }
                if ($this->coverage !== null) {
                    $expansions[] = $this->coverage->describe($described);
                    $described = $this->coverage->size();
                }
                if (!self::send($socket, serialize($expansions))) {
                    break;
                }
            }
        } catch (\Throwable) {
            // The parent reads no answer and does this work itself.
        }
        // End without running the parent's shutdown functions and destructors.
        if (function_exists('posix_kill')) {
            posix_kill(getmypid(), SIGKILL);
        }
        exit(0);
    }

    /**
     * Whether the search may end at the state with these events.
     *
     * @param list<array<int, mixed>> $events
     */
    private static function mayStop(array $events): bool
    {
        foreach ($events as $event) {
            if ($event[0] === self::FATAL || ($event[0] === self::SUCCESSOR && ($event[3] !== null || $event[4] !== null))) {
                return true;
            }
        }
        return false;
    }

    /** @param resource $socket */
    private static function send($socket, string $message): bool
    {
        $data = pack('J', strlen($message)) . $message;
        for ($written = 0; $written < strlen($data); $written += $count) {
            $count = @fwrite($socket, substr($data, $written, 1 << 20));
            if ($count === false || $count === 0) {
                return false;
            }
        }
        return true;
    }

    /** @param resource $socket */
    private static function receive($socket): ?string
    {
        $header = self::read($socket, 8);
        if ($header === null) {
            return null;
        }
        return self::read($socket, unpack('J', $header)[1]);
    }

    /** @param resource $socket */
    private static function read($socket, int $length): ?string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = @fread($socket, min($length - strlen($data), 1 << 20));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /**
     * Successors of a state as events, in the order one worker meets them:
     *
     * - [SUCCESSOR, fingerprint (null outside the constraints), state (when it
     *   may be new or failed a check), invariant failure (checked when the
     *   state was not seen yet), action property failure, action index, values
     *   of the state predicates and of the actions, counts for -coverage,
     *   fingerprint and constraint of a state left out, for -dump]
     * - [FATAL, counted as generated, exit code, messages, last state or null,
     *   action index or null]: the search stops here.
     *
     * A worker only knows the states seen before its batch, so it may check
     * invariants on a state that merge then finds was seen; merge ignores
     * that failure, as one worker would never have checked.
     *
     * @param array<string, Value> $state
     * @return list<array<int, mixed>>
     */
    private function expand(array $state, string $fingerprint, int $level, ?string $values, bool $encode): array
    {
        $events = [];
        $deadlocked = true;
        $randomness = $this->evaluator->randomness;
        $this->generator->intermediates = 0;
        foreach ($this->actions as $index => $action) {
            $this->level = $level;
            $this->action = $action;
            $randomness->enter("next {$index} {$fingerprint}");
            if ($this->coverage !== null) {
                $this->coverage->frame = $this->coverage->root(CoverageReport::root('next', $action->expr));
            }
            try {
                $this->generator->nextStates($action->expr, $action->scope, $action->locals, $state, function (array $partial) use ($state, $fingerprint, $level, $values, $index, $encode, $randomness, &$events, &$deadlocked): void {
                    $deadlocked = false;
                    // Apart from the choices of the action, which rebuildTrace repeats without checking.
                    $random = $randomness->enter('check ' . count($events) . " {$fingerprint}");
                    $event = $this->examine($state, $level, $values, $index, $partial, $encode);
                    $randomness->leave($random);
                    $events[] = $event;
                    if ($this->endsSearch($event)) {
                        throw new StopExpansion();
                    }
                }, $index);
            } catch (StopExpansion) {
                return $events;
            } catch (TlaEvaluationError|TlaAssertionError $error) {
                $events[] = [self::FATAL, false, $error->getExitCode(), [$error->getMessage()], null, null];
                return $events;
            } finally {
                if ($this->coverage !== null) {
                    $this->coverage->frame = $this->coverage->off;
                }
            }
        }
        if ($this->generator->intermediates > 0) {
            $events[] = [self::INTERMEDIATE, $this->generator->intermediates];
        }
        if ($deadlocked && $this->checkDeadlock) {
            $events[] = [self::FATAL, false, 11, ['Deadlock reached.'], null, null];
        } elseif ($this->graph !== null && ($failure = self::failureIn($values)) !== null) {
            $events[] = [self::FATAL, false, $failure[0], $failure[1], null, null];
        } elseif ($this->graph !== null) {
            try {
                $randomness->enter("stutter {$fingerprint}");
                $events[] = [self::STUTTER, $this->evaluatePredicates(true, $state, $state, $values)];
            } catch (Violation $violation) {
                $events[] = [self::FATAL, false, $violation->exitCode, $violation->messages, null, null];
            } catch (TlaEvaluationError|TlaAssertionError $error) {
                $events[] = [self::FATAL, false, $error->getExitCode(), [$error->getMessage()], null, null];
            }
        }
        $this->level = $level;
        return $events;
    }

    /**
     * Whether the search stops at this event, so that the other successors of its
     * state need not be found: there may be more of them than there is time for.
     * It is the rule of merge.
     *
     * @param array<int, mixed> $event
     */
    private function endsSearch(array $event): bool
    {
        if ($event[0] === self::FATAL) {
            return true;
        }
        if ($event[3] === null && $event[4] === null) {
            return false;
        }
        // An invariant, then an action property.
        foreach ([$event[3], $event[4]] as $failure) {
            if ($failure !== null && !($this->options->isContinuing && in_array($failure[0], [12, 13], true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, Value> $state
     * @param array<string, Value> $partial
     * @return array<int, mixed>
     */
    private function examine(array $state, int $level, ?string $values, int $index, array $partial, bool $encode): array
    {
        $next = $this->complete($partial);
        if ($next === null) {
            $missing = array_values(array_diff($this->variables, array_keys($partial)));
            return [self::FATAL, true, 75, [
                'Successor state is not completely specified by action ' . $this->actions[$index]->label . ' of the next-state relation. The following variable'
                . (count($missing) === 1 ? ' is' : 's are') . ' not defined: ' . implode(', ', $missing) . '.',
            ], self::encode($partial, $encode), $index];
        }
        $this->level = $level + 1;
        $invariantFailure = null;
        $propertyFailure = null;
        $stateValues = null;
        $stepValues = null;
        $counts = null;
        try {
            $inModel = $this->satisfiesConstraints($next, $state);
            $excluded = !$inModel && $this->options->dump?->hasExcludedStates() ? [$this->fingerprint($next), $this->excludedBy] : null;
            $fingerprint = $inModel ? $this->fingerprint($next) : null;
            $seen = $fingerprint !== null && $this->states->has($fingerprint);
            if ($encode && $fingerprint !== null && !$seen) {
                // In a worker: merge meets this state here first, so it finds any
                // later copy of it in this worker's slice already seen.
                $this->states->add($fingerprint);
            }
            if (!$seen) {
                $before = $this->coverage?->take();
                try {
                    foreach ($this->invariants as [$name, $expr, $scope, $locals]) {
                        if (!$this->holds('invariant', $name, $expr, $scope, $locals, $next, null)) {
                            $invariantFailure = [12, ["Invariant {$name} is violated."], true];
                            break;
                        }
                    }
                } catch (Violation $violation) {
                    $invariantFailure = [$violation->exitCode, $violation->messages, true];
                } catch (TlaAssertionError $error) {
                    $invariantFailure = [$error->getExitCode(), [$error->getMessage()], false];
                } finally {
                    if ($before !== null) {
                        // Apart, for merge to add if the state is new.
                        $counts = [$this->coverage->take(), $this->worker, $fingerprint === null ? '' : $this->hashValues($next)];
                        $this->coverage->counts = $before;
                    }
                }
            }
            $this->level = $level;
            foreach ($this->impliedActions as [$name, $expr, $scope, $locals]) {
                if (!$this->holds('action property', $name, $expr, $scope, $locals, $state, $next)) {
                    $propertyFailure = [13, ["Action property {$name} is violated."], true];
                    break;
                }
            }
            if ($this->graph !== null && $fingerprint !== null && ($this->options->isContinuing || ($invariantFailure === null && $propertyFailure === null))) {
                $failure = self::failureIn($values);
                if ($failure !== null) {
                    return [self::FATAL, true, $failure[0], $failure[1], null, null];
                }
                $stepValues = $this->evaluatePredicates(true, $state, $next, $values);
                $this->level = $level + 1;
                $stateValues = $seen ? null : $this->evaluateStatePredicates($next);
            }
        } catch (Violation $violation) {
            // A constraint or action property could not be evaluated.
            if ($invariantFailure === null) {
                return [self::FATAL, true, $violation->exitCode, $violation->messages, self::encode($next, $encode), $index];
            }
            $propertyFailure = [$violation->exitCode, $violation->messages, true];
        } catch (TlaEvaluationError|TlaAssertionError $error) {
            if ($invariantFailure === null) {
                return [self::FATAL, true, $error->getExitCode(), [$error->getMessage()], null, null];
            }
            $propertyFailure = [$error->getExitCode(), [$error->getMessage()], false];
        } finally {
            $this->level = $level;
        }
        $keep = ($fingerprint !== null && (!$seen || $this->options->maxDepth !== null)) || $excluded !== null || $invariantFailure !== null || $propertyFailure !== null;
        $event = [self::SUCCESSOR, $fingerprint, $keep ? self::encode($next, $encode) : null, $invariantFailure, $propertyFailure, $index, $stateValues, $stepValues];
        // Workers send many of these.
        return $counts === null && $excluded === null ? $event : [...$event, $counts, $excluded];
    }

    /**
     * Applies the events of one state's expansion to the search, as one worker
     * would have done while generating them.
     *
     * @param list<array<int, mixed>> $events
     */
    private function merge(array $events, string $parent, int $level): void
    {
        $steps = [];
        $parentNumber = null;
        foreach ($events as $event) {
            if ($event[0] === self::STUTTER) {
                // First, so that a behavior that just stops is preferred.
                array_unshift($steps, [$parent, $event[1]]);
                if ($this->options->dump?->hasStuttering()) {
                    $this->options->dump->addStuttering($parent);
                }
                continue;
            }
            if ($event[0] === self::INTERMEDIATE) {
                $this->generated += $event[1];
                continue;
            }
            if ($event[0] === self::COUNTS) {
                $this->addCounts($event[1], $event[2]);
                continue;
            }
            if ($event[0] === self::FATAL) {
                [, $counted, $exitCode, $messages, $last, $index] = $event;
                if ($counted) {
                    $this->generated++;
                    if ($index !== null) {
                        $this->coverage?->count($this->actionSlots[$index][0]);
                    }
                }
                throw new Violation($exitCode, $messages, $parent, $last === null ? null : [self::decode($last), $this->actions[$index]->label, $this->actions[$index]]);
            }
            [, $fingerprint, $next, $invariantFailure, $propertyFailure, $index, $stateValues, $stepValues] = $event;
            [$counts, $excluded] = [$event[8] ?? null, $event[9] ?? null];
            $this->generated++;
            $unseen = true;
            if ($fingerprint !== null) {
                $unseen = !$this->states->has($fingerprint);
                if ($unseen) {
                    $this->states->add($fingerprint, $parentNumber ??= $this->states->find($parent));
                    $this->depth = max($this->depth, $level + 1);
                    if ($this->sockets !== []) {
                        $this->newFingerprints .= $fingerprint;
                    }
                }
            }
            if ($this->options->dump !== null && ($fingerprint !== null || $excluded !== null)) {
                $this->dumpStep($parent, $level + 1, $this->actions[$index], $fingerprint, $unseen ? self::decode($next) : null, $excluded);
            }
            if ($this->coverage !== null) {
                $this->coverage->count($this->actionSlots[$index][0]);
                if ($unseen && $fingerprint !== null) {
                    $this->coverage->count($this->actionSlots[$index][1]);
                }
                if ($unseen && $counts !== null) {
                    $this->addCounts($counts[0], $counts[1]);
                    $this->addValuesTaken($counts[2]);
                }
            }
            foreach ([$unseen ? $invariantFailure : null, $propertyFailure] as $failure) {
                if ($failure !== null) {
                    [$exitCode, $messages, $withState] = $failure;
                    $violation = new Violation($exitCode, $messages, $parent, $withState ? [self::decode($next), $this->actions[$index]->label, $this->actions[$index]] : null);
                    $exitCode === 12 || $exitCode === 13 ? $this->violate($violation) : throw $violation;
                }
            }
            if ($fingerprint !== null && $unseen) {
                if ($this->successors === null) {
                    $this->queue->enqueue([$next, $fingerprint, $level + 1, $stateValues]);
                }
                $this->graph?->addState($stateValues);
            }
            if ($fingerprint !== null && $this->successors !== null) {
                $this->successors[] = [$next, $fingerprint];
            }
            if ($fingerprint !== null) {
                $steps[] = [$fingerprint, $stepValues];
            }
        }
        $this->graph?->setSteps($parent, $steps);
    }

    // The file of -dump

    private function placeOf(Expr $expr): string
    {
        $extent = $this->model->extents?->of($expr);
        $module = Extents::moduleOf($expr->span);
        return $extent === null ? "line {$expr->span->line}, col {$expr->span->column} of module {$module}" : Extents::format($extent, $module);
    }

    /**
     * @param array<string, Value>|null $state when it was not seen before
     * @param array{string, string}|null $excluded fingerprint of a state outside the constraints, and the constraint
     */
    private function dumpStep(string $parent, int $level, Action $action, ?string $fingerprint, ?array $state, ?array $excluded): void
    {
        $dump = $this->options->dump;
        if ($fingerprint === null) {
            if (isset($this->excluded[$excluded[0]])) {
                $state = null;
            }
            $this->excluded[$excluded[0]] = true;
        }
        $label = $dump->isGraph() ? (string) preg_replace('/^<(.*?) line \d+, col \d+ .*$/', '$1', $action->label) : '';
        $this->level = $level;
        $this->action = $action;
        $dump->addStep($parent, $fingerprint ?? $excluded[0], $label, $level, $state === null ? null : $this->describeForDump($state), $state === null || !$dump->isGraph() ? null : $this->describeState($state), $excluded[1] ?? null);
    }

    /** @param array<string, Value> $state */
    private function describeForDump(array $state): string
    {
        // An ALIAS that needs the next state cannot be used here.
        $aliased = $this->alias === null || !$this->options->dump?->isGraph() ? $state : $this->applyAlias($this->alias, $state, null, $this->level, $this->action);
        return isset($aliased['_ALIASEvalError']) ? $this->describeState($state) : ($aliased === $state ? $this->describeState($state) : $this->formatState($aliased));
    }

    // Coverage

    /**
     * @param array<int, int> $counts by slot
     * @param int|null $worker who numbered the slots; null for this process
     */
    private function addCounts(array $counts, ?int $worker): void
    {
        if ($worker !== null) {
            $slots = $this->known[$worker][1] ?? [];
            foreach ($counts as $slot => $count) {
                $this->coverage->totals[$slots[$slot] ?? $slot] = ($this->coverage->totals[$slots[$slot] ?? $slot] ?? 0) + $count;
            }
            return;
        }
        $this->coverage->add($counts);
    }

    /**
     * The hash of the value of each variable, 8 bytes each.
     *
     * @param array<string, Value> $state
     */
    private function hashValues(array $state): string
    {
        $hashes = '';
        foreach ($state as $value) {
            $hashes .= hash('xxh3', $value->getKey(), true);
        }
        return $hashes;
    }

    private function addValuesTaken(string $hashes): void
    {
        foreach ($hashes === '' ? [] : $this->variables as $index => $variable) {
            $this->valuesTaken[$variable][substr($hashes, 8 * $index, 8)] = true;
        }
    }

    private function reportCoverage(): void
    {
        $this->coverage->add($this->coverage->take());
        $predicates = [];
        $add = static function (string $kind, ?string $name, Expr $expr, Scope $scope, array $locals) use (&$predicates): void {
            // Actions that differ only in the values of their parameters count together.
            $predicates[CoverageReport::root($kind, $expr)] ??= [$kind, $name, $expr, $scope, $locals];
        };
        $definitions = array_map(static fn (object $entry) => $entry instanceof DefinedOperator ? $entry->definition->body : null, $this->model->root->entries);
        foreach ($this->init as $conjunct) {
            $add('init', in_array($conjunct[0], $definitions, true) ? 'Init' : null, ...$conjunct);
        }
        $actions = $this->actions;
        usort($actions, static fn (Action $one, Action $other) => [$one->span->file, $one->span->line, $one->span->column] <=> [$other->span->file, $other->span->line, $other->span->column]);
        foreach ($actions as $action) {
            $add('next', $action->name, $action->expr, $action->scope, $action->locals);
        }
        foreach ($this->invariants as $index => [$name, $expr, $scope, $locals]) {
            // The others come from PROPERTY.
            $add('invariant', $index < count($this->model->config->invariants) ? $name : null, $expr, $scope, $locals);
        }
        foreach ([...$this->actionConstraints, ...$this->constraints] as [$name, $expr, $scope]) {
            $add('constraint', $name, $expr, $scope, []);
        }
        foreach ([...$this->impliedInits, ...$this->impliedActions] as [, $expr, $scope, $locals]) {
            $add('property', null, $expr, $scope, $locals);
        }
        foreach ((new CoverageReport($this->model, $this->coverage))->lines(array_map(count(...), $this->valuesTaken), array_values($predicates), microtime(true) - $this->start) as $line) {
            $line[2] ?? false ? $this->messages->warning($line[0], $line[1]) : $this->messages->info($line[0], $line[1]);
        }
    }

    // Simulation

    /**
     * Follows random behaviors. As in TLC, each step picks an action that has
     * successors, checks all of these, and goes to one of them.
     *
     * @return int the exit code
     */
    private function simulate(Simulation $simulation): int
    {
        $initial = [];
        foreach ($this->queue as [$state]) {
            $initial[] = $state;
        }
        $this->queue = new \SplQueue();
        // Nothing is remembered from one step to the next: every state is checked.
        $this->states = new StateSet();
        $checksLiveness = $this->graph !== null;
        $this->graph = null;
        $randomness = $this->evaluator->randomness;
        while ($initial !== [] && !$this->evaluator->isStopRequested && ($simulation->traces === null || $this->traces < $simulation->traces)) {
            $this->traces++;
            $randomness->enter("behavior {$this->traces}");
            $this->behavior = [[$initial[$randomness->pick(count($initial))], '<Initial predicate>', null]];
            try {
                for ($level = 1; ($simulation->depth < 0 || $level <= $simulation->depth) && !$this->evaluator->isStopRequested; $level++) {
                    $step = $this->pickStep($level, $simulation->isGenerate);
                    if ($step === null) {
                        break;
                    }
                    $this->behavior[] = $step;
                }
            } catch (Violation $violation) {
                // On to the next behavior.
                $this->violate($violation);
            }
            $this->generated += $this->generator->intermediates;
            $this->generator->intermediates = 0;
            if ($checksLiveness) {
                $exitCode = $this->checkTemporalProperties($this->graphOfBehavior());
                if ($exitCode !== 0 && !$this->options->isContinuing) {
                    return $exitCode;
                }
                if ($exitCode !== 0) {
                    $this->errors[] = $exitCode;
                }
            }
            $this->depth = max($this->depth, count($this->behavior));
        }
        return 0;
    }

    /** @return array{array<string, Value>, string, Action}|null the next state, how it came about and its action, or null when there is none */
    private function pickStep(int $level, bool $isGenerate): ?array
    {
        [$state] = end($this->behavior);
        $randomness = $this->evaluator->randomness;
        $context = "{$this->traces} {$level}";
        $left = array_keys($this->actions);
        while ($left !== []) {
            $randomness->enter("action {$context} " . count($left));
            $position = $randomness->pick(count($left));
            $index = $left[$position];
            $left[$position] = $left[count($left) - 1];
            array_pop($left);
            $action = $this->actions[$index];
            $this->level = $level;
            $this->action = $action;
            $successors = [];
            $check = function (array $partial) use ($state, $level, $index, &$successors): void {
                $this->generated++;
                $this->coverage?->count($this->actionSlots[$index][0]);
                $event = $this->examine($state, $level, null, $index, $partial, false);
                if ($event[0] === self::FATAL) {
                    [, , $exitCode, $messages, $last] = $event;
                    throw new Violation($exitCode, $messages, '', $last === null ? null : [$last, $this->actions[$index]->label, $this->actions[$index]]);
                }
                [, $fingerprint, $next, $invariantFailure, $propertyFailure] = $event;
                if ($this->coverage !== null) {
                    $this->addCounts($event[8][0], null);
                    $this->addValuesTaken($event[8][2]);
                    if ($fingerprint !== null) {
                        $this->coverage->count($this->actionSlots[$index][1]);
                    }
                }
                $failure = $invariantFailure ?? $propertyFailure;
                if ($failure !== null) {
                    throw new Violation($failure[0], $failure[1], '', $failure[2] ? [$next, $this->actions[$index]->label, $this->actions[$index]] : null);
                }
                if ($fingerprint !== null) {
                    $successors[] = $next;
                }
            };
            if ($this->coverage !== null) {
                $this->coverage->frame = $this->coverage->root(CoverageReport::root('next', $action->expr));
            }
            try {
                $randomness->enter("step {$context} {$index}");
                $candidates = [];
                $this->generator->nextStates($action->expr, $action->scope, $action->locals, $state, $isGenerate ? static function (array $partial) use (&$candidates): void {
                    $candidates[] = $partial;
                } : $check, $index);
                if ($candidates !== []) {
                    // -generate looks at the state it goes to only, so that each constraint is evaluated once a step.
                    $randomness->enter("successor {$context}");
                    $check($candidates[$randomness->pick(count($candidates))]);
                    return $successors === [] ? null : [$successors[0], $action->label, $action];
                }
            } catch (TlaEvaluationError|TlaAssertionError $error) {
                throw new Violation($error->getExitCode(), [$error->getMessage()], '');
            } finally {
                if ($this->coverage !== null) {
                    $this->coverage->frame = $this->coverage->off;
                }
            }
            if ($successors !== []) {
                $randomness->enter("successor {$context}");
                return [$successors[$randomness->pick(count($successors))], $action->label, $action];
            }
        }
        if ($this->checkDeadlock) {
            throw new Violation(11, ['Deadlock reached.'], '');
        }
        return null;
    }

    /** The behavior just simulated as a graph, in which it may also stop at any state. */
    private function graphOfBehavior(): StateGraph
    {
        $graph = new StateGraph(new StateSet());
        $steps = [];
        $previous = null;
        foreach ($this->behavior as $index => [$state, , $action]) {
            $this->level = $index + 1;
            $this->action = $action;
            $fingerprint = $this->fingerprint($state);
            if (!isset($steps[$fingerprint])) {
                $values[$fingerprint] = $this->evaluatePredicates(false, $state, null);
                $graph->states->add($fingerprint);
                $graph->addState($values[$fingerprint], isInitial: $index === 0);
                $steps[$fingerprint] = [[$fingerprint, $this->evaluatePredicates(true, $state, $state, $values[$fingerprint])]];
            }
            if ($previous !== null) {
                [$before, $from] = $previous;
                $this->level = $index;
                $steps[$from][] = [$fingerprint, $this->evaluatePredicates(true, $before, $state, $values[$from])];
            }
            $previous = [$state, $fingerprint];
        }
        foreach ($steps as $fingerprint => $after) {
            $graph->setSteps((string) $fingerprint, $after);
        }
        return $graph;
    }

    // Temporal properties

    /**
     * The values of the state predicates, or the error that evaluating them gave
     * (see failureIn). As in TLC, that error only counts when the state's steps are
     * recorded: a violated invariant or a deadlock is reported before it.
     *
     * @param array<string, Value> $state
     */
    private function evaluateStatePredicates(array $state): string
    {
        try {
            return $this->evaluatePredicates(false, $state, null);
        } catch (Violation $violation) {
            return "\x03" . serialize([$violation->exitCode, $violation->messages]);
        } catch (TlaEvaluationError|TlaAssertionError $error) {
            return "\x03" . serialize([$error->getExitCode(), [$error->getMessage()]]);
        }
    }

    /** @return array{int, list<string>}|null exit code and messages */
    private static function failureIn(?string $values): ?array
    {
        return $values !== null && str_starts_with($values, "\x03") ? unserialize(substr($values, 1), ['allowed_classes' => false]) : null;
    }

    /**
     * The values of the state predicates in a state, or of the actions on a
     * step, for StateGraph: "\x02" for the predicates of the other kind.
     *
     * @param array<string, Value> $state
     * @param array<string, Value>|null $next
     * @param string|null $stateValues for a step, the values of the state predicates before it
     */
    private function evaluatePredicates(bool $areActions, array $state, ?array $next, ?string $stateValues = null): string
    {
        $values = '';
        foreach ($this->translator->predicates as $index => $predicate) {
            if ($predicate->isAction !== $areActions) {
                $values .= "\x02";
            } elseif (($predicate->guard !== null && $stateValues[$predicate->guard] === "\x00") || ($state === $next && $predicate->expr instanceof AngleAction)) {
                // An action that is not enabled is not taken, and <<A>>_v changes v.
                $values .= "\x00";
            } else {
                $holds = $this->holds('temporal property', $this->predicateNames[$index] ??= "at {$predicate->expr->span}", $predicate->expr, $predicate->scope, $predicate->locals, $state, $next);
                $values .= $holds ? "\x01" : "\x00";
            }
        }
        return $values;
    }

    /**
     * Looks for a behavior allowed by the specification that satisfies the
     * negation of a property, and prints it. Every infinite behavior of a finite
     * graph ends up going around a cycle, so it is enough to look for those.
     *
     * As in TLC, a property that a finite behavior is enough to violate, such as
     * `[][]P`, fails as an invariant does, with that behavior only.
     *
     * @return int the exit code
     */
    private function checkTemporalProperties(StateGraph $graph): int
    {
        $branches = [];
        foreach ($this->denied as [$name, $denied]) {
            foreach (Branch::of(Formula::all([...$this->assumed, $denied])) as $branch) {
                $branches[] = [$name, $branch];
            }
        }
        $products = [];
        $getProduct = static function (Branch $branch) use ($graph, &$products): Product {
            $key = Product::keyOf($branch);
            if (!isset($products[$key])) {
                // Each may be as large as the graph: only the last ones are kept.
                $products = array_slice($products, -3, null, true);
                $products[$key] = new Product($graph, $branch->rest, $branch->almostAlways);
            }
            return $products[$key];
        };
        $shortest = null;
        foreach ($branches as [$name, $branch]) {
            $path = $branch->isFinitary() ? $getProduct($branch)->settledPath() : null;
            if ($path !== null && ($shortest === null || count($path) < count($shortest[1]))) {
                $shortest = [$name, $path];
            }
        }
        if ($shortest !== null) {
            [$name, $path] = $shortest;
            $this->reportTemporal($name);
            $this->printStates($this->replay($graph->states->getFingerprints(self::withoutRepetitions($path))));
            return 12;
        }
        foreach ($branches as [$name, $branch]) {
            $behavior = (new CycleFinder($getProduct($branch), $branch))->find();
            if ($behavior !== null) {
                $this->reportTemporal($name);
                $this->printBehavior($graph, ...$behavior);
                return 13;
            }
        }
        return 0;
    }

    private function reportTemporal(string $name): void
    {
        $this->messages->error(Messages::TEMPORAL_VIOLATED, "Temporal property {$name} was violated.");
        $this->messages->error(Messages::COUNTER_EXAMPLE, 'The following behavior constitutes a counter-example:');
    }

    /**
     * Leaves out the steps that change nothing.
     *
     * @param list<int> $path
     * @return list<int>
     */
    private static function withoutRepetitions(array $path): array
    {
        return array_values(array_filter($path, static fn (int $index) => $index === 0 || $path[$index] !== $path[$index - 1], ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param list<int> $path states up to the one that starts the cycle
     * @param list<int> $cycle states after it, back to it
     */
    private function printBehavior(StateGraph $graph, array $path, array $cycle): void
    {
        $back = count(self::withoutRepetitions($path));
        $states = self::withoutRepetitions([...$path, ...$cycle]);
        $trace = $this->replay($graph->states->getFingerprints($states));
        if (count($states) === $back) {
            $this->printStates($trace, $back, end($trace)[2]);
            $this->messages->state($back + 1, 'Stuttering', Messages::STUTTERING);
            if ($this->assumed === []) {
                $this->messages->warning(Messages::GENERAL, 'This behavior stops because the specification has no fairness condition to forbid it, such as WF_vars(Next).');
            }
            return;
        }
        [, $label, $action] = array_pop($trace);
        $this->printStates($trace, $back, $action);
        $this->messages->backTo($back, $label);
    }

    /**
     * @param array<string, Value> $state
     * @return array<string, Value>|string
     */
    private static function encode(array $state, bool $encode): array|string
    {
        return $encode ? StateCodec::encode($state) : $state;
    }

    /**
     * @param array<string, Value>|string $state
     * @return array<string, Value>
     */
    private static function decode(array|string $state): array
    {
        return is_string($state) ? StateCodec::decode($state) : $state;
    }

    /**
     * @param array<string, Value> $state
     * @param array<string, Value>|null $previous
     */
    private function satisfiesConstraints(array $state, ?array $previous): bool
    {
        foreach ($this->constraints as [$name, $expr, $scope]) {
            if (!$this->holds('constraint', $name, $expr, $scope, [], $state, null)) {
                $this->excludedBy = $this->placeOf($expr);
                return false;
            }
        }
        if ($previous !== null && $this->actionConstraints !== []) {
            // In a formula about a step, the level is that of the state it leaves.
            $this->level--;
            try {
                foreach ($this->actionConstraints as [$name, $expr, $scope]) {
                    if (!$this->holds('action constraint', $name, $expr, $scope, [], $previous, $state)) {
                        $this->excludedBy = $this->placeOf($expr);
                        return false;
                    }
                }
            } finally {
                $this->level++;
            }
        }
        return true;
    }

    /** The exit code when something cannot be evaluated: 76 is for an invariant after an initial state. */
    private function codeOfFailure(string $kind): int
    {
        return $kind === 'invariant' && $this->level > 1 ? 76 : 75;
    }

    /**
     * Evaluates an invariant, property or constraint in a state (or a step).
     *
     * @param array<string, mixed> $locals
     * @param array<string, Value> $state
     * @param array<string, Value>|null $next
     */
    private function holds(string $kind, string $name, Expr $expr, Scope $scope, array $locals, array $state, ?array $next): bool
    {
        $this->evaluator->setStates($state, $next);
        $coverage = $this->coverage;
        $root = null;
        if ($coverage !== null) {
            $frame = $coverage->frame;
            $root = match ($kind) {
                'temporal property' => $coverage->off,
                'action constraint' => $coverage->root(CoverageReport::root('constraint', $expr)),
                'action property' => $coverage->root(CoverageReport::root('property', $expr)),
                default => $coverage->root(CoverageReport::root($kind, $expr)),
            };
            $coverage->frame = $root;
        }
        try {
            $value = $this->evaluator->evaluate($expr, $scope, $locals);
        } catch (TlaEvaluationError $error) {
            throw new Violation($this->codeOfFailure($kind), ['Evaluating ' . $kind . " {$name} failed.\n" . $error->getMessage()], null, [$state, '']);
        } finally {
            if ($coverage !== null) {
                $coverage->frame = $frame;
            }
        }
        if ($coverage !== null && str_ends_with($kind, 'constraint')) {
            $coverage->count($coverage->slotOf($root, $value === BoolValue::of(true) ? Coverage::TAKEN : Coverage::OTHER));
        }
        if (!$value instanceof BoolValue) {
            throw new Violation($this->codeOfFailure($kind), ["The {$kind} {$name} is not a boolean: " . Values::format($value)], null, [$state, '']);
        }
        return $value->value;
    }

    /**
     * The state with its variables in declaration order, or null when one is missing.
     *
     * @param array<string, Value> $partial
     * @return array<string, Value>|null
     */
    private function complete(array $partial): ?array
    {
        $state = [];
        foreach ($this->variables as $variable) {
            if (!isset($partial[$variable])) {
                return null;
            }
            $state[$variable] = $partial[$variable];
        }
        return $state;
    }

    /** @param array<string, Value> $state */
    private function fingerprint(array $state): string
    {
        // A VIEW is evaluated in the smallest of the permuted states, which must then be built.
        if ($this->symmetryKeys !== null && $this->view === null) {
            return hash('xxh128', $this->symmetryKeys->getKey($state), true);
        }
        if ($this->symmetry !== []) {
            // The smallest, comparing variable by variable.
            $smallest = $state;
            foreach ($this->symmetry as $map) {
                $permuted = [];
                $order = 0;
                foreach ($state as $name => $value) {
                    $permuted[$name] = Values::permute($value, $map);
                    if ($order === 0) {
                        $order = Values::compare($permuted[$name], $smallest[$name]);
                        if ($order > 0) {
                            break;
                        }
                    }
                }
                if ($order < 0) {
                    $smallest = $permuted;
                }
            }
            return $this->plainFingerprint($smallest);
        }
        return $this->plainFingerprint($state);
    }

    /** @param array<string, Value> $state */
    private function plainFingerprint(array $state): string
    {
        if ($this->view !== null) {
            $this->evaluator->setStates($state, null);
            $key = $this->evaluator->evaluate($this->view[0], $this->view[1])->getKey();
        } else {
            // As the key of a tuple of the values.
            $key = '<';
            foreach ($state as $value) {
                $key .= $value->getKey();
            }
            $key .= '>';
        }
        return hash('xxh128', $key, true);
    }

    // Traces

    private function printTrace(Violation $violation): void
    {
        $trace = $violation->at === null ? [] : $this->rebuildTrace($violation->at);
        if ($violation->last !== null && $violation->last[1] !== '') {
            $trace[] = $violation->last;
        }
        if ($trace === []) {
            return;
        }
        $this->messages->error(Messages::BEHAVIOR, 'The behavior up to this point is:');
        $this->printStates($trace, isError: true);
    }

    /** @param array<string, Value> $state the whole trace of an error */
    private function showInitialState(array $state): string
    {
        $aliased = $this->alias === null ? $state : $this->applyAlias($this->alias, $state, $state, 1, null);
        $this->counterExample = [[new RecordValue($aliased)], [null], null];
        return rtrim($aliased === $state ? $this->describeState($state) : $this->formatState($aliased));
    }

    /**
     * @param list<array{0: array<string, Value>, 1: string, 2?: Action|null}> $trace
     * @param int|null $back the position, from 1, of the state after the last one, when the trace ends in a cycle
     * @param Action|null $closing the action that goes back to it
     * @param bool $isError whether the last state is the one with the error, which -difftrace shows whole, as TLC does
     */
    private function printStates(array $trace, ?int $back = null, ?Action $closing = null, bool $isError = false): void
    {
        $shown = [];
        $actions = [];
        $previous = null;
        foreach ($trace as $index => $entry) {
            [$state, $label] = $entry;
            $actions[] = $entry[2] ?? null;
            $next = $trace[$index + 1][0] ?? ($back === null ? $state : $trace[$back - 1][0]);
            $aliased = $this->alias === null ? $state : $this->applyAlias($this->alias, $state, $next, $index + 1, $entry[2] ?? null);
            $shown[] = new RecordValue($aliased);
            $changed = $aliased;
            if ($this->options->showsDifferences && $previous !== null && !($isError && $index === count($trace) - 1)) {
                $changed = array_filter($aliased, static fn (Value $value, string $name) => !isset($previous[$name]) || $previous[$name]->getKey() !== $value->getKey(), ARRAY_FILTER_USE_BOTH);
            }
            $previous = $aliased;
            $this->messages->state($index + 1, "{$label}\n" . ($changed === $state ? $this->describeState($state) : $this->formatState($changed, count($aliased))));
        }
        $this->counterExample = [$shown, [...$actions, $closing], $back];
        $this->plainTrace = array_column($trace, 0);
    }

    /**
     * What ALIAS makes of a state: the fields of a record take the place of the
     * variables; any other value changes nothing. It may use the next state.
     *
     * @param array{Expr, Scope} $alias
     * @param array<string, Value> $state
     * @param array<string, Value>|null $next
     * @return array<string, Value>
     */
    private function applyAlias(array $alias, array $state, ?array $next, int $level, ?Action $action): array
    {
        $this->level = $level;
        $this->action = $action;
        $this->evaluator->setStates($state, $next);
        try {
            $value = Values::canonical($this->evaluator->evaluate($alias[0], $alias[1]));
        } catch (TlaError $error) {
            return [...$state, '_ALIASEvalError' => new StringValue($error->getMessage())];
        }
        if (!$value instanceof FunctionLike) {
            return $state;
        }
        [$fields, $values] = $value->getPairs();
        $aliased = [];
        foreach ($fields as $index => $field) {
            if (!$field instanceof StringValue) {
                return $state;
            }
            $aliased[$field->value] = $values[$index];
        }
        if ($alias[0] instanceof RecordCtor) {
            // Traces are read in the order the alias is written in.
            $aliased = array_replace(array_intersect_key($alias[0]->fields, $aliased), $aliased);
        }
        return $aliased === [] ? $state : $aliased;
    }

    /**
     * Finds again the states from an initial state to the one with the given
     * fingerprint, following the recorded parents.
     *
     * @return list<array{0: array<string, Value>, 1: string, 2?: Action|null}>
     */
    private function rebuildTrace(string $fingerprint): array
    {
        if ($this->simulation !== null) {
            return $this->behavior;
        }
        $state = $this->states->find($fingerprint);
        return $state === null ? [] : $this->replay($this->states->getFingerprints($this->states->pathTo($state)));
    }

    /**
     * Generates again the states with the given fingerprints, each a successor
     * of the one before.
     *
     * @param non-empty-list<string> $chain
     * @return list<array{0: array<string, Value>, 1: string, 2?: Action|null}>
     */
    private function replay(array $chain): array
    {
        if ($this->simulation !== null) {
            return $this->replayBehavior($chain);
        }
        $level = 0;
        $find = function (string $target) use (&$level): \Closure {
            return function (array $partial) use ($target, &$level): void {
                $state = $this->complete($partial);
                // A VIEW may use the level, which is that of the new state.
                $this->level = $level + 1;
                $isFound = $state !== null && $this->fingerprint($state) === $target;
                $this->level = $level;
                if ($isFound) {
                    throw new FoundState($state);
                }
            };
        };
        $trace = [];
        try {
            $this->level = $level;
            $this->evaluator->randomness->enter('init');
            $this->generator->initStates($this->init, $find($chain[0]));
            return [];
        } catch (FoundState $found) {
            $trace[] = [$found->state, '<Initial predicate>', null];
        }
        foreach (array_slice($chain, 1) as $position => $target) {
            [$previous] = end($trace);
            $this->level = ++$level;
            $step = null;
            foreach ($this->actions as $index => $action) {
                $this->evaluator->randomness->enter("next {$index} {$chain[$position]}");
                try {
                    $this->generator->nextStates($action->expr, $action->scope, $action->locals, $previous, $find($target));
                } catch (FoundState $found) {
                    $step = [$found->state, $action->label, $action];
                    break;
                }
            }
            if ($step === null) {
                break;
            }
            $trace[] = $step;
        }
        return $trace;
    }

    /**
     * The states with the given fingerprints, from the simulated behavior.
     *
     * @param non-empty-list<string> $chain
     * @return list<array{array<string, Value>, string, Action|null}>
     */
    private function replayBehavior(array $chain): array
    {
        $fingerprints = array_map(fn (array $entry) => $this->fingerprint($entry[0]), $this->behavior);
        $trace = [$this->behavior[0]];
        foreach (array_slice($chain, 1) as $position => $target) {
            foreach ($fingerprints as $index => $fingerprint) {
                if ($fingerprint === $chain[$position] && ($fingerprints[$index + 1] ?? null) === $target) {
                    $trace[] = $this->behavior[$index + 1];
                    break;
                }
            }
        }
        return $trace;
    }

    /**
     * A state as traces show it: its variables, or with -view its VIEW.
     *
     * @param array<string, Value> $state
     */
    private function describeState(array $state): string
    {
        if ($this->view === null || !$this->options->showsView) {
            return $this->formatState($state);
        }
        [$expr, $scope] = $this->view;
        $names = $expr instanceof Tuple ? array_map(static fn (Expr $item) => $item instanceof OpApply && $item->prefix === [] && $item->args === [] ? $item->name : '', $expr->elements) : [];
        if ($names !== [] && array_diff($names, $this->variables) === []) {
            return $this->formatState(array_intersect_key($state, array_flip($names)), 2);
        }
        $this->evaluator->setStates($state);
        return Values::format($this->evaluator->evaluate($expr, $scope)) . "\n";
    }

    /**
     * @param array<string, Value> $state
     * @param int|null $size how many variables it has, when these are not all
     */
    private function formatState(array $state, ?int $size = null): string
    {
        if (count($state) === 1 && ($size ?? 1) === 1) {
            return array_key_first($state) . ' = ' . Values::format(reset($state)) . "\n";
        }
        $text = '';
        foreach ($state as $name => $value) {
            $text .= "/\\ {$name} = " . Values::format($value) . "\n";
        }
        return $text;
    }

    private function finish(int $exitCode): CheckResult
    {
        if ($this->coverage !== null && $this->actions !== []) {
            $this->reportCoverage();
        }
        $distinct = count($this->states);
        $left = $this->queue->count();
        if ($this->simulation !== null) {
            $this->messages->info(Messages::STATISTICS_SIMULATION, "{$this->generated} states generated in {$this->traces} behaviors of at most {$this->depth} states.");
        } elseif ($this->options->maxDepth !== null) {
            $this->messages->info(Messages::STATISTICS_DEPTH_FIRST, "{$this->generated} states generated, {$distinct} distinct states found.");
        } else {
            if ($this->options->isTool && !$this->constantOnly) {
                $this->reportProgress();
            }
            $this->messages->info(Messages::STATISTICS, "{$this->generated} states generated, {$distinct} distinct states found, {$left} states left on queue.");
            $this->messages->info(Messages::DEPTH, "The depth of the complete state graph search is {$this->depth}.");
        }
        $seconds = microtime(true) - $this->start;
        $this->messages->info(Messages::FINISHED, $this->options->isTool
            ? 'Finished in ' . (int) round(1000 * $seconds) . 'ms at (' . date('Y-m-d H:i:s') . ')'
            : sprintf('Finished in %.2fs', $seconds));
        return new CheckResult($exitCode, $this->generated, $distinct, $left, $this->depth);
    }

    /** TLCGet("level"), TLCGet("distinct"), ... */
    private function statistic(string $name): ?Value
    {
        $simulation = $this->simulation;
        return match ($name) {
            'level' => IntValue::of($this->level + $this->evaluator->primes),
            'diameter' => IntValue::of($simulation === null ? $this->depth : $this->level),
            'distinct' => $simulation === null ? IntValue::of(count($this->states)) : null,
            'generated' => IntValue::of($this->generated),
            'queue' => $simulation === null ? IntValue::of($this->queue->count()) : null,
            'duration' => IntValue::of((int) (microtime(true) - $this->start)),
            'action' => $this->describeAction($this->action),
            'config' => new RecordValue([
                'mode' => new StringValue($simulation === null ? 'bfs' : ($simulation->isGenerate ? 'generate' : 'simulate')),
                'depth' => IntValue::of($simulation->depth ?? -1),
                'deadlock' => BoolValue::of($this->checkDeadlock),
                'worker' => IntValue::of($this->workers),
                'seed' => new StringValue((string) $this->evaluator->randomness->seed),
                'traces' => IntValue::of($simulation->traces ?? -1),
                'install' => new StringValue(dirname(__DIR__, 2) . '/bin/tla'),
            ]),
            'revision' => new RecordValue(array_map(
                static fn (int|string $value) => is_int($value) ? IntValue::of($value) : new StringValue($value),
                self::REVISION,
            )),
            'stats' => new RecordValue($simulation === null ? [
                'distinct' => IntValue::of(count($this->states)),
                'diameter' => IntValue::of($this->depth),
                'worker' => IntValue::of(0),
                'duration' => IntValue::of((int) (microtime(true) - $this->start)),
                'generated' => IntValue::of($this->generated),
                'initial' => IntValue::of($this->states->countInitial()),
                'queue' => IntValue::of($this->queue->count()),
            ] : [
                'traces' => IntValue::of($this->traces),
                'behavior' => new RecordValue(['id' => IntValue::of($this->traces), 'actions' => $this->countActions()]),
                'worker' => IntValue::of(0),
                'duration' => IntValue::of((int) (microtime(true) - $this->start)),
                'generated' => IntValue::of($this->generated),
            ]),
            'counterexample' => $this->describeCounterExample(),
            default => null,
        };
    }

    /** What TLC calls [name, location, context], without where the action ends, which is not kept. */
    private function describeAction(?Action $action): RecordValue
    {
        $module = $action === null ? '--TLA+ BUILTINS--' : (string) preg_replace('/\.tla$/', '', basename($action->span->file));
        $context = array_filter($action->locals ?? [], static fn (mixed $local) => $local instanceof Value);
        return new RecordValue([
            'name' => new StringValue($action->name ?? 'Init'),
            'location' => new RecordValue([
                'beginLine' => IntValue::of($action->span->line ?? 0),
                'beginColumn' => IntValue::of($action->span->column ?? 0),
                'module' => new StringValue($module),
            ]),
            'context' => $context === [] ? new TupleValue([]) : new RecordValue($context),
        ]);
    }

    /** An action in the file of -dumpTrace. */
    private function describeStep(?Action $action): RecordValue
    {
        $extent = $action === null ? null : $this->model->extents?->of($action->expr);
        [$line, $column, $endLine, $endColumn] = $extent ?? [$action->span->line ?? 0, $action->span->column ?? 0, $action->span->line ?? 0, $action->span->column ?? 0];
        $context = array_filter($action->locals ?? [], static fn (mixed $local) => $local instanceof Value);
        return new RecordValue([
            'name' => new StringValue($action->name ?? 'UnnamedAction'),
            ...($context === [] ? [] : ['context' => new RecordValue($context)]),
            'location' => new RecordValue([
                'beginLine' => IntValue::of($line),
                'beginColumn' => IntValue::of($column),
                'endLine' => IntValue::of($endLine),
                'endColumn' => IntValue::of($endColumn),
                'module' => new StringValue($action === null ? '--TLA+ BUILTINS--' : Extents::moduleOf($action->span)),
            ]),
        ]);
    }

    /** How often each action was taken in the behavior being simulated. */
    private function countActions(): Value
    {
        $counts = array_fill_keys(array_map(static fn (Action $action) => $action->name, $this->actions), 0);
        foreach ($this->behavior as [, , $action]) {
            if ($action !== null) {
                $counts[$action->name]++;
            }
        }
        return $counts === [] ? new TupleValue([]) : new RecordValue(array_map(IntValue::of(...), $counts));
    }

    /** TLCExt!CounterExample: the reported trace as a graph. */
    private function describeCounterExample(bool $withEnds = false): RecordValue
    {
        [$states, $actions, $back] = $this->counterExample;
        $describe = fn (?Action $action) => $withEnds ? $this->describeStep($action) : $this->describeAction($action);
        $nodes = array_map(static fn (Value $state, int $index) => new TupleValue([IntValue::of($index + 1), $state]), $states, array_keys($states));
        $steps = [];
        for ($index = 1; $index < count($nodes); $index++) {
            $steps[] = new TupleValue([$nodes[$index - 1], $describe($actions[$index]), $nodes[$index]]);
        }
        if ($back !== null) {
            $steps[] = new TupleValue([$nodes[count($nodes) - 1], $describe($actions[count($nodes)]), $nodes[$back - 1]]);
        }
        return new RecordValue(['action' => Values::makeSet($steps), 'state' => Values::makeSet($nodes)]);
    }

    // Reading the specification

    private function processSpecification(): void
    {
        $config = $this->model->config;
        $next = [];
        if ($config?->specification !== null) {
            if ($config->init !== null || $config->next !== null) {
                throw new TlaConfigError('The configuration file cannot specify both SPECIFICATION and INIT/NEXT.');
            }
            [$expr, $scope] = $this->definition($config->specification, 'specification');
            foreach ($this->conjuncts($expr, $scope, [], false) as [$conjunct, $conjunctScope, $locals]) {
                $level = $this->levels->of($conjunct, $conjunctScope, $this->levels->ofLocals($locals));
                if ($level <= Levels::STATE) {
                    $this->init[] = [$conjunct, $conjunctScope, $locals];
                } elseif ($conjunct instanceof Unary && $conjunct->operator === '[]' && $conjunct->operand instanceof BoxAction) {
                    $next[] = [$conjunct->operand->action, $conjunctScope, $locals];
                } elseif ($level === Levels::TEMPORAL) {
                    $this->assumedFormulas[] = [$conjunct, $conjunctScope, $locals];
                } else {
                    throw new TlaConfigError("TLC cannot handle this conjunct of the specification {$config->specification} (at {$conjunct->span})");
                }
            }
        } elseif ($config?->init === null && $config?->next === null) {
            $this->constantOnly = true;
            return;
        } else {
            if ($config->init === null) {
                throw new TlaConfigError('The configuration file did not specify the initial state predicate (INIT or SPECIFICATION).');
            }
            [$expr, $scope] = $this->definition($config->init, 'initial predicate');
            $this->init[] = [$expr, $scope, []];
            if ($config->next !== null) {
                [$expr, $scope] = $this->definition($config->next, 'next-state relation');
                $next[] = [$expr, $scope, []];
            }
        }
        if (count($next) > 1) {
            throw new TlaConfigError('TLC cannot handle a specification with more than one next-state relation.');
        }
        if ($next === []) {
            throw new TlaConfigError('The configuration file did not specify the next-state relation (NEXT or SPECIFICATION).');
        }
        [$expr, $scope, $locals] = $next[0];
        $this->splitActions($expr, $scope, $locals, null);

        foreach ($config->constraints as $name) {
            [$expr, $scope] = $this->definition($name, 'constraint');
            $this->constraints[] = [$name, $expr, $scope];
        }
        foreach ($config->actionConstraints as $name) {
            [$expr, $scope] = $this->definition($name, 'action constraint');
            $this->actionConstraints[] = [$name, $expr, $scope];
        }
        if ($config->view !== null) {
            $this->view = $this->definition($config->view, 'view');
        }
        if ($config->symmetry !== null) {
            $this->processSymmetry($config->symmetry);
        }
        if ($config->alias !== null) {
            $this->alias = $this->definition($config->alias, 'alias');
        }
        if ($config->postcondition !== null) {
            $this->postconditions[] = [$config->postcondition, ...$this->definition($config->postcondition, 'postcondition')];
        }
    }

    /**
     * SYMMETRY names a set of permutations of model values. States that one of
     * them maps to each other count as one, as in TLC: the fingerprint is that
     * of the smallest among the permuted states.
     */
    private function processSymmetry(string $name): void
    {
        [$expr, $scope] = $this->definition($name, 'symmetry set');
        $this->evaluator->setStates(null);
        $set = $this->evaluator->toSet($this->evaluator->evaluate($expr, $scope), $expr);
        $generators = [];
        foreach ($set->getElements() as $permutation) {
            if (!$permutation instanceof FunctionLike) {
                throw new TlaConfigError("The symmetry set {$name} must contain permutations, not " . Values::format($permutation));
            }
            [$domain, $images] = $permutation->getPairs();
            $map = [];
            foreach ($domain as $index => $element) {
                if (!$element instanceof ModelValue) {
                    throw new TlaConfigError("The symmetry set {$name} may only permute model values, not " . Values::format($element));
                }
                $map[$element->name] = $images[$index];
            }
            $generators[] = $map;
        }
        $this->symmetry = self::generateGroup($generators);
        $images = array_merge(...array_map(array_values(...), $this->symmetry));
        if ($this->symmetry !== [] && array_filter($images, static fn (Value $image) => !$image instanceof ModelValue) === []) {
            $this->symmetryKeys = new Symmetry($this->symmetry);
        }
    }

    /**
     * Every permutation obtained by applying some of the given ones in turn,
     * other than the one that changes nothing: Permutations(A) \cup
     * Permutations(B) also stands for permuting both, as in TLC.
     *
     * @param list<array<string, Value>> $generators
     * @return list<array<string, Value>>
     */
    private static function generateGroup(array $generators): array
    {
        $group = [];
        $pending = [[]];
        while ($pending !== []) {
            $map = array_pop($pending);
            foreach ($generators as $generator) {
                $product = [];
                foreach ($map + $generator as $name => $_) {
                    $image = $map[$name] ?? new ModelValue($name);
                    $image = $image instanceof ModelValue ? $generator[$image->name] ?? $image : $image;
                    if (!$image instanceof ModelValue || $image->name !== $name) {
                        $product[$name] = $image;
                    }
                }
                ksort($product);
                $key = implode(',', array_map(static fn (string $name, Value $image) => $name . '>' . $image->getKey(), array_keys($product), $product));
                if ($product !== [] && !isset($group[$key])) {
                    $group[$key] = $product;
                    $pending[] = $product;
                }
            }
        }
        return array_values($group);
    }

    private function processProperties(): void
    {
        $config = $this->model->config;
        foreach ($config->invariants ?? [] as $name) {
            [$expr, $scope] = $this->definition($name, 'invariant');
            $this->invariants[] = [$name, $expr, $scope, []];
        }
        $temporal = [];
        foreach ($config->properties ?? [] as $name) {
            [$expr, $scope] = $this->definition($name, 'property');
            foreach ($this->conjuncts($expr, $scope, []) as [$conjunct, $conjunctScope, $locals]) {
                if ($conjunct instanceof Unary && $conjunct->operator === '[]') {
                    $operand = $conjunct->operand;
                    if ($operand instanceof BoxAction) {
                        $this->impliedActions[] = [$name, $operand, $conjunctScope, $locals];
                    } elseif ($this->levels->of($operand, $conjunctScope, $this->levels->ofLocals($locals)) < Levels::ACTION) {
                        $label = $operand instanceof OpApply && $operand->args === [] ? $operand->name : $name;
                        $this->invariants[] = [$label, $operand, $conjunctScope, $locals];
                    } else {
                        $temporal[] = [$name, $conjunct, $conjunctScope, $locals];
                    }
                    continue;
                }
                $level = $this->levels->of($conjunct, $conjunctScope, $this->levels->ofLocals($locals));
                if ($level <= Levels::STATE) {
                    $this->impliedInits[] = [$name, $conjunct, $conjunctScope, $locals];
                } elseif ($level === Levels::TEMPORAL) {
                    $temporal[] = [$name, $conjunct, $conjunctScope, $locals];
                } else {
                    throw new TlaConfigError("The property {$name} is an action-level formula; TLC checks [][A]_v, not A (at {$conjunct->span})");
                }
            }
        }
        if ($temporal === []) {
            return;
        }
        $this->assumed = array_map(fn (array $formula) => $this->translator->translate(...$formula), $this->assumedFormulas);
        foreach ($temporal as [$name, $conjunct, $conjunctScope, $locals]) {
            $this->denied[] = [$name, $denied = $this->translator->translate($conjunct, $conjunctScope, $locals, false)];
            // Reports a formula TLC does not handle before exploring anything.
            Branch::of(Formula::all([...$this->assumed, $denied]));
        }
        if (!$this->options->checksLiveness) {
            $this->warnings[] = 'Temporal properties are not checked (-lncheck off).';
            $this->denied = [];
            return;
        }
        $this->graph = new StateGraph($this->states);
        if ($this->symmetry !== []) {
            $this->warnings[] = 'Declaring symmetry during liveness checking is dangerous. It might cause TLC to miss violations of the stated liveness properties.';
        }
    }

    /** What the command line adds to the configuration. */
    private function processOptions(): void
    {
        $options = $this->options;
        foreach ($options->invariants as $text) {
            $expr = $this->readOption($text, '-inv');
            $this->invariants[] = [$text, $expr, $this->model->root, []];
        }
        if ($options->invariantLevel !== null) {
            $expr = $this->readOption("LET _T == INSTANCE TLC _N == INSTANCE Naturals IN _N!<(_T!TLCGet(\"level\"), {$options->invariantLevel})", '-invlevel');
            $this->invariants[] = ["TLCGet(\"level\") < {$options->invariantLevel}", $expr, $this->model->root, []];
        }
        foreach ($options->postconditions as $name) {
            [$module, $operator] = explode('!', $name);
            $this->postconditions[] = $module === $this->model->module->name
                ? [$name, ...$this->definition($operator, 'postcondition')]
                : [$name, $this->readOption("LET _M == INSTANCE {$module} IN _M!{$operator}", '-postCondition'), $this->model->root];
        }
        if ($options->loadedTrace !== null) {
            $this->followTrace($options->loadedTrace);
        }
        if ($options->maxDepth !== null && $this->graph !== null) {
            throw new TlaConfigError('The depth-first search (-dfid) cannot check temporal properties. Leave out -dfid, or add -lncheck off.');
        }
    }

    /**
     * Makes a constraint of a trace that -dumpTrace json wrote: up to its last
     * state, only its states are looked at. The state number is part of what tells
     * states apart, since a trace may visit one twice; the state after the end of a
     * cycle gets the number of the one that it goes back to.
     */
    private function followTrace(string $path): void
    {
        $data = json_decode((string) @file_get_contents($path));
        $nodes = $data->counterexample->state ?? null;
        if (!is_array($nodes) || $nodes === []) {
            throw new TlaConfigError("There is no trace in {$path} (-loadTrace needs a file that -dumpTrace json wrote).");
        }
        $names = array_values(array_intersect($this->variables, array_keys(get_object_vars($nodes[0][1] ?? new \stdClass()))));
        if ($names === []) {
            throw new TlaConfigError("The trace in {$path} has none of the variables of the specification.");
        }
        $states = [];
        foreach ($nodes as $node) {
            $states[] = json_encode(array_map(fn (string $name) => self::sortFields($node[1]->{$name} ?? null), $names), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $last = count($states);
        $target = $last + 1;
        foreach ($data->counterexample->action ?? [] as $step) {
            if ($step[2][0] <= $step[0][0]) {
                $target = $step[2][0];
            }
        }
        $trace = implode(', ', array_map(static fn (string $state) => '"' . addcslashes($state, '"\\') . '"', $states));
        $prefix = 'LET _T == INSTANCE TLC _N == INSTANCE Naturals _J == INSTANCE Json IN';
        $this->constraints[] = ["-loadTrace {$path}", $this->readOption("{$prefix} IF _N!>(_T!TLCGet(\"level\"), {$last}) THEN TRUE ELSE _J!ToJson(<<" . implode(', ', $names) . ">>) = <<{$trace}>>[_T!TLCGet(\"level\")]", '-loadTrace'), $this->model->root];
        $this->view = [$this->readOption("{$prefix} <<IF _N!>(_T!TLCGet(\"level\"), {$last}) THEN {$target} ELSE _T!TLCGet(\"level\"), " . implode(', ', $this->variables) . '>>', '-loadTrace'), $this->model->root];
    }

    /** JSON with the fields of each object in alphabetical order, as ToJson writes them. */
    private static function sortFields(mixed $data): mixed
    {
        if ($data instanceof \stdClass) {
            $fields = array_map(self::sortFields(...), get_object_vars($data));
            ksort($fields, SORT_STRING);
            return (object) $fields;
        }
        return is_array($data) ? array_map(self::sortFields(...), $data) : $data;
    }

    /** An expression of the command line about a state, in the scope of the specification. */
    private function readOption(string $text, string $option): Expr
    {
        try {
            $expr = $this->model->parse($text, $option);
        } catch (TlaError $error) {
            throw new TlaConfigError("Cannot use the expression of {$option}: {$error->getMessage()}");
        }
        if ($this->levels->of($expr, $this->model->root, []) > Levels::STATE) {
            throw new TlaConfigError("The expression of {$option} must be about one state, without primes or temporal operators.");
        }
        return $expr;
    }

    /**
     * The body of a definition the configuration names.
     *
     * @return array{Expr, Scope}
     */
    private function definition(string $name, string $role): array
    {
        $entry = $this->model->root->entries[$name] ?? null;
        if (!$entry instanceof DefinedOperator) {
            throw new TlaConfigError("The {$role} {$name} specified in the configuration file is not defined in the specification.");
        }
        if ($entry->definition->params !== []) {
            throw new TlaConfigError("The {$role} {$name} specified in the configuration file must not take arguments.");
        }
        return [$entry->definition->body, $entry->scope];
    }

    /**
     * The conjuncts of a formula, through definitions and `\A` over constant sets.
     *
     * @param array<string, mixed> $locals
     * @param bool $splitsStates whether to go on into the definition of a state predicate
     * @return list<array{Expr, Scope, array<string, mixed>}>
     */
    private function conjuncts(Expr $expr, Scope $scope, array $locals, bool $splitsStates = true): array
    {
        if ($expr instanceof Junction && $expr->operator === '/\\') {
            return array_merge(...array_map(fn (Expr $item) => $this->conjuncts($item, $scope, $locals, $splitsStates), $expr->items));
        }
        if ($expr instanceof Binary && $expr->operator === '/\\') {
            return [...$this->conjuncts($expr->left, $scope, $locals, $splitsStates), ...$this->conjuncts($expr->right, $scope, $locals, $splitsStates)];
        }
        if ($expr instanceof Label) {
            return $this->conjuncts($expr->body, $scope, $locals, $splitsStates);
        }
        if ($expr instanceof Quantified && $expr->quantifier === '\A' && $expr->bounds !== []
            && $this->levels->of($expr, $scope, $this->levels->ofLocals($locals)) === Levels::TEMPORAL) {
            $this->evaluator->setStates(null);
            $conjuncts = [];
            foreach (iterator_to_array($this->evaluator->enumerateBounds($expr->bounds, $scope, $locals), false) as $bound) {
                array_push($conjuncts, ...$this->conjuncts($expr->body, $scope, $bound, $splitsStates));
            }
            return $conjuncts;
        }
        if ($expr instanceof OpApply && !array_key_exists($expr->name, $locals)) {
            try {
                [$name, $entry] = $this->evaluator->resolve($expr, $scope, $locals);
            } catch (TlaError) {
                return [[$expr, $scope, $locals]];
            }
            if ($entry instanceof DefinedOperator && count($entry->definition->params) === count($expr->args)
                && ($expr->args === [] || $this->levels->of($expr, $scope, $this->levels->ofLocals($locals)) === Levels::TEMPORAL)) {
                $bound = [];
                foreach ($this->evaluator->makeArguments(new EntryOperator($name, $entry), $expr->args, $scope, $locals) as $index => $arg) {
                    $bound[$entry->definition->params[$index]->name] = $arg;
                }
                $body = [$entry->definition->body, $entry->scope, $bound];
                return !$splitsStates && $expr->args === [] && $this->levels->of($expr, $scope, $this->levels->ofLocals($locals)) <= Levels::STATE
                    ? [$body]
                    : $this->conjuncts(...$body, splitsStates: $splitsStates);
            }
        }
        return [[$expr, $scope, $locals]];
    }

    /**
     * Splits the next-state relation into actions as TLC's Tool.getActions does.
     *
     * @param array<string, mixed> $locals
     * @param array{string, string}|null $name the enclosing definition and its argument list
     */
    private function splitActions(Expr $expr, Scope $scope, array $locals, ?array $name): void
    {
        if ($expr instanceof OpApply && !($expr->prefix === [] && array_key_exists($expr->name, $locals))) {
            try {
                $this->evaluator->setStates(null);
                [$defined, $entry] = $this->evaluator->resolve($expr, $scope, $locals);
                if ($entry instanceof DefinedOperator) {
                    $args = $this->evaluator->evaluateArgs(new EntryOperator($defined, $entry), $expr->args, $scope, $locals);
                    $bodyLocals = [];
                    $shown = [];
                    foreach ($entry->definition->params as $index => $param) {
                        $bodyLocals[$param->name] = $args[$index];
                        $shown[] = $args[$index] instanceof Value ? Values::format($args[$index]) : $param->name;
                    }
                    $arguments = $shown === [] ? '' : '(' . implode(',', $shown) . ')';
                    $this->splitActions($entry->definition->body, $entry->scope, $bodyLocals, [$defined, $arguments]);
                    return;
                }
            } catch (TlaError) {
                // Arguments that are not constant: the call is one action.
            }
        }
        if ($expr instanceof Quantified && $expr->quantifier === '\\E' && $expr->bounds !== []) {
            $count = count($this->actions);
            try {
                $this->evaluator->setStates(null);
                // Past the size of a set that may be built, this is one action, found
                // successor by successor: `\E S \in SUBSET (1..40)` has too many to make first.
                $bindings = iterator_to_array($this->evaluator->enumerateBounds($expr->bounds, $scope, $locals, SetValue::$maxSize), false);
            } catch (TlaError) {
                $bindings = null;
            }
            if ($bindings !== null && $bindings !== []) {
                foreach ($bindings as $bound) {
                    $this->splitActions($expr->body, $scope, $bound, $name);
                }
                return;
            }
            array_splice($this->actions, $count);
        }
        if (($expr instanceof Junction || $expr instanceof Binary) && $expr->operator === '\\/') {
            foreach ($expr instanceof Junction ? $expr->items : [$expr->left, $expr->right] as $item) {
                $this->splitActions($item, $scope, $locals, $name);
            }
            return;
        }
        $start = $this->startOf($expr);
        $this->actions[] = new Action($this->label($name, $start, $expr), $expr, $scope, $locals, $name[0] ?? 'Action', $start);
    }

    /** Where an expression starts: an infix node's span is its operator's. */
    private function startOf(Expr $expr): Span
    {
        return match (true) {
            $expr instanceof Binary => $this->startOf($expr->left),
            $expr instanceof Postfix => $this->startOf($expr->operand),
            $expr instanceof FunctionApply => $this->startOf($expr->function),
            default => $expr->span,
        };
    }

    /** @param array{string, string}|null $name */
    private function label(?array $name, Span $span, Expr $expr): string
    {
        // Editors look for where it ends too.
        $extent = $this->options->isTool ? $this->model->extents?->of($expr) : null;
        $module = Extents::moduleOf($span);
        $location = $extent === null ? "line {$span->line}, col {$span->column} of module {$module}" : Extents::format($extent, $module);
        return $name === null ? "<Action {$location}>" : "<{$name[0]}{$name[1]} {$location}>";
    }
}
