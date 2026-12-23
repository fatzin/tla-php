<?php

declare(strict_types=1);

namespace TlaPhp\Cli;

use TlaPhp\Check\CheckOptions;
use TlaPhp\Check\Checkpoint;
use TlaPhp\Check\Messages;
use TlaPhp\Check\ModelChecker;
use TlaPhp\Check\Simulation;
use TlaPhp\Check\StateDump;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Model;
use TlaPhp\Eval\Randomness;
use TlaPhp\Syntax\Extents;
use TlaPhp\Value\IntValue;

/** `tla check`: reads the options, which are those of TLC, and checks a specification. */
final class CheckCommand
{
    /** Options of TLC that change nothing here, and how many values each takes. */
    private const array IGNORED = [
        'cleanup' => 0, 'gzip' => 0, 'modelcheck' => 0, 'fp' => 1, 'fpbits' => 1, 'fpmem' => 1,
        'noTE' => 0, 'noTEBin' => 0, 'noGenerateSpecTE' => 0, 'noGenerateSpecTEBin' => 0,
    ];

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(private $stdout, private $stderr)
    {
    }

    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        try {
            return $this->check($arguments);
        } catch (\InvalidArgumentException $error) {
            fwrite($this->stderr, $error->getMessage() . "\n");
            return 1;
        }
    }

    /** @param list<string> $arguments */
    private function check(array $arguments): int
    {
        $spec = $config = $checkDeadlock = $mode = $traces = $userFile = $traceDirectory = $recover = $metadir = null;
        $workers = 1;
        $seed = null;
        $memory = '4G';
        $depth = Simulation::DEFAULT_DEPTH;
        $options = [];
        while ($arguments !== []) {
            $argument = (string) array_shift($arguments);
            if (!str_starts_with($argument, '-')) {
                if ($spec !== null) {
                    throw new \InvalidArgumentException('tla check takes one specification.');
                }
                $spec = $argument;
                continue;
            }
            $name = (string) preg_replace('/^--?/', '', $argument);
            $next = static function (string $what) use (&$arguments, $name): string {
                return array_shift($arguments) ?? throw new \InvalidArgumentException("-{$name} needs {$what}.");
            };
            $number = static function (string $what, int $min = 0, int $max = PHP_INT_MAX) use (&$arguments, $name): int {
                $value = filter_var(array_shift($arguments) ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
                return $value === false ? throw new \InvalidArgumentException("-{$name} needs {$what}.") : $value;
            };
            switch ($name) {
                case 'config':
                    $config = $next('a file');
                    break;
                case 'memory':
                    $memory = $next('a size, such as 8G');
                    break;
                case 'deadlock':
                case 'no-deadlock':
                    $checkDeadlock = false;
                    break;
                case 'workers':
                    $value = $next('a number or auto');
                    if ($value !== 'auto' && (!ctype_digit($value) || (int) $value === 0)) {
                        throw new \InvalidArgumentException('-workers needs a number or auto.');
                    }
                    $workers = $value === 'auto' ? Application::countCores() : (int) $value;
                    break;
                case 'seed':
                    $seed = $number('a 32-bit integer', IntValue::MIN, IntValue::MAX);
                    break;
                case 'simulate':
                case 'generate':
                    $mode = $name;
                    if (preg_match('/^num=(\d+)$/', $arguments[0] ?? '', $match) === 1) {
                        $traces = (int) $match[1];
                        array_shift($arguments);
                    }
                    break;
                case 'depth':
                    $depth = $number('a number of steps, or -1 for no limit', -1);
                    break;
                case 'coverage':
                    $options['coverage'] = $number('a number of minutes between reports');
                    break;
                case 'continue':
                    $options['isContinuing'] = true;
                    break;
                case 'difftrace':
                    $options['showsDifferences'] = true;
                    break;
                case 'view':
                    $options['showsView'] = true;
                    break;
                case 'tool':
                    $options['isTool'] = true;
                    break;
                case 'terse':
                    $options['isTerse'] = true;
                    break;
                case 'nowarning':
                    $options['hasWarnings'] = false;
                    break;
                case 'dfid':
                    $options['maxDepth'] = $number('the most states in a behavior');
                    break;
                case 'lncheck':
                    $strategy = strtolower($next('default, final or off'));
                    if (!in_array($strategy, ['default', 'final', 'off'], true)) {
                        throw new \InvalidArgumentException('-lncheck needs default, final or off.');
                    }
                    $options['checksLiveness'] = $strategy !== 'off';
                    break;
                case 'maxSetSize':
                    $options['maxSetSize'] = $number('a number of elements', 0, IntValue::MAX);
                    break;
                case 'inv':
                    $options['invariants'][] = $next('an expression');
                    break;
                case 'invlevel':
                    $options['invariantLevel'] = $number('a number of states', 0, IntValue::MAX);
                    break;
                case 'postCondition':
                    $postcondition = $next('a name Module!Operator');
                    if (preg_match('/^\w+!\w+$/', $postcondition) !== 1) {
                        throw new \InvalidArgumentException("-postCondition needs a name Module!Operator, not {$postcondition}.");
                    }
                    $options['postconditions'][] = $postcondition;
                    break;
                case 'dump':
                    $dump = $next('a file');
                    $format = null;
                    if (preg_match('/^dot(,|$)/i', $dump) === 1 && $arguments !== []) {
                        $format = array_slice(explode(',', strtolower($dump)), 1);
                        $unknown = array_diff($format, StateDump::OPTIONS);
                        if ($unknown !== []) {
                            throw new \InvalidArgumentException('-dump dot has no option ' . reset($unknown) . ', only ' . implode(', ', StateDump::OPTIONS) . '.');
                        }
                        $dump = $next('a file');
                    }
                    $options['dump'] = new StateDump($dump, $format);
                    break;
                case 'dumpTrace':
                    $format = strtolower($next('a format, json or tla, and a file'));
                    if ($format !== 'json' && $format !== 'tla') {
                        throw new \InvalidArgumentException("-dumpTrace knows the formats json and tla, not {$format}.");
                    }
                    $options['traceFiles'][] = [$format, $next('a format, json or tla, and a file')];
                    break;
                case 'loadTrace':
                    $format = strtolower($next('the format json and a file'));
                    if ($format !== 'json') {
                        throw new \InvalidArgumentException("-loadTrace knows the format json, which -dumpTrace writes, not {$format}.");
                    }
                    $options['loadedTrace'] = $next('the format json and a file');
                    break;
                case 'generateSpecTE':
                    $options['traceSpecification'] ??= '';
                    break;
                case 'teSpecOutDir':
                    $traceDirectory = $next('a directory');
                    break;
                case 'checkpoint':
                    $minutes = $number('a number of minutes between checkpoints, or 0 for none');
                    $options['checkpointInterval'] = $minutes === 0 ? null : 60.0 * $minutes;
                    break;
                case 'recover':
                    $recover = $next('the directory of a checkpoint');
                    break;
                case 'metadir':
                    $metadir = $next('a directory');
                    break;
                case 'userFile':
                    $userFile = $next('a file');
                    break;
                default:
                    if (!isset(self::IGNORED[$name])) {
                        throw new \InvalidArgumentException("Unknown option `{$argument}`.");
                    }
                    if (self::IGNORED[$name] === 1) {
                        $next('a value');
                    }
            }
        }
        if ($spec === null) {
            throw new \InvalidArgumentException('Usage: tla check Spec.tla [-config Model.cfg] [-deadlock] [-workers N] [-seed N]; tla --help lists the other options.');
        }
        $given = array_filter(['-dump' => $options['dump'] ?? null, '-dfid' => $options['maxDepth'] ?? null, '-checkpoint' => $options['checkpointInterval'] ?? null, '-recover' => $recover], static fn (mixed $value) => $value !== null);
        if ($mode !== null && $given !== []) {
            throw new \InvalidArgumentException(array_key_first($given) . " does not work with -{$mode}, which does not look at every state.");
        }
        if (isset($given['-dfid']) && $workers > 1) {
            throw new \InvalidArgumentException('-dfid works with one worker only.');
        }
        if (isset($given['-dfid']) && (isset($given['-checkpoint']) || $recover !== null)) {
            throw new \InvalidArgumentException('A depth-first search (-dfid) has no checkpoints.');
        }
        if (isset($given['-dump']) && $recover !== null) {
            throw new \InvalidArgumentException('-dump needs every state from the start, so it does not work with -recover.');
        }
        if (isset($options['traceSpecification'])) {
            $options['traceSpecification'] = $traceDirectory ?? dirname($spec);
        }
        if ($mode !== null && isset($options['loadedTrace'])) {
            throw new \InvalidArgumentException("-loadTrace does not work with -{$mode}.");
        }
        $home = $metadir ?? dirname($spec) . '/states';
        $options['checkpointDirectory'] = $home . '/' . date('y-m-d-H-i-s') . '-' . getmypid();
        return $this->start($spec, $config, $checkDeadlock, $workers, $mode === null ? null : new Simulation($traces, $depth, $mode === 'generate'), $seed, $memory, $userFile, $recover === null ? null : [$recover, $home], $options);
    }

    /**
     * @param array{string, string}|null $recover the checkpoint to go on from, and where they are
     * @param array<string, mixed> $options those of CheckOptions
     */
    private function start(string $spec, ?string $config, ?bool $checkDeadlock, int $workers, ?Simulation $simulation, ?int $seed, string $memory, ?string $userFile, ?array $recover, array $options): int
    {
        try {
            $recovered = $recover === null ? null : Checkpoint::open(...$recover);
        } catch (TlaError $error) {
            fwrite($this->stderr, $error->getMessage() . "\n");
            return $error->getExitCode();
        }
        if ($recovered !== null) {
            if ($seed !== null && $seed !== $recovered->seed) {
                throw new \InvalidArgumentException("The checkpoint is of a run with -seed {$recovered->seed}. Leave out -seed to go on with it.");
            }
            $seed = $recovered->seed;
            $options['checkpointDirectory'] = $recovered->directory;
        }
        $options = new CheckOptions(...$options, recovered: $recovered);
        // Also when PHP has no limit: a search without one takes the memory of the whole machine.
        ini_set('memory_limit', $memory);
        $output = function (string $text): void {
            fwrite($this->stdout, $text . "\n");
        };
        $print = $output;
        if ($userFile !== null) {
            $file = @fopen($userFile, 'w');
            if ($file === false) {
                throw new \InvalidArgumentException("Cannot write {$userFile}, the file for what the specification prints (-userFile).");
            }
            $print = static function (string $text) use ($file): void {
                fwrite($file, $text . "\n");
            };
        }
        $seed ??= random_int(0, IntValue::MAX);
        $messages = new Messages($output, $options->isTool, $options->hasWarnings);
        try {
            if ($options->isTool) {
                $this->announce($messages, $spec, $workers, $simulation, $seed);
            }
            $needsExtents = $options->coverage !== null || $options->dump !== null || $options->traceFiles !== [] || $options->isTool;
            $model = Model::load($spec, $config, $print, $needsExtents ? new Extents() : null);
            $model->evaluator->randomness = new Randomness($seed);
            if ($options->isTool) {
                foreach ($model->getLoader()->getModules() as $module) {
                    $output('Semantic processing of module ' . $module->name);
                }
                $messages->info(Messages::PARSED, 'SANY finished.');
                $messages->info(Messages::STARTING, 'Starting... (' . date('Y-m-d H:i:s') . ')');
            } else {
                $output('TLA-PHP ' . Application::VERSION . ', checking ' . $model->module->name . " with seed {$seed} (a TLC-compatible model checker)");
            }
            return (new ModelChecker($model, $output, $checkDeadlock, $workers, $simulation, $options))->run()->exitCode;
        } catch (TlaError $error) {
            if ($options->isTool) {
                $messages->error(Messages::codeOf($error->getExitCode(), $error->getMessage()), $error->getMessage());
                $messages->info(Messages::FINISHED, 'Finished in 0ms at (' . date('Y-m-d H:i:s') . ')');
            } else {
                fwrite($this->stderr, $error->getMessage() . "\n");
            }
            return $error->getExitCode();
        }
    }

    /** What TLC says before it reads the specification, for the editors that read it. */
    private function announce(Messages $messages, string $spec, int $workers, ?Simulation $simulation, int $seed): void
    {
        $messages->info(Messages::VERSION, 'TLA-PHP ' . Application::VERSION);
        $mode = $simulation === null ? 'Running breadth-first search Model-Checking' : 'Running Random Simulation';
        $memory = (int) (memory_get_usage(true) / 1048576);
        $messages->info($simulation === null ? Messages::MODE : Messages::MODE_SIMULATION, "{$mode} with fp 0 and seed {$seed} with {$workers} worker" . ($workers === 1 ? '' : 's')
            . ' on ' . Application::countCores() . " cores with {$memory}MB heap and 0MB offheap memory [pid: " . getmypid() . '] (' . PHP_OS_FAMILY . ', PHP ' . PHP_VERSION . ').');
        $messages->info(Messages::PARSING, 'Starting SANY...');
        fwrite($this->stdout, 'Parsing file ' . (realpath($spec) ?: $spec) . "\n");
    }
}
