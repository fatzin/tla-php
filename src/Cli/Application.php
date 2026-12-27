<?php

declare(strict_types=1);

namespace TlaPhp\Cli;

use TlaPhp\Config\ConfigParser;
use TlaPhp\Eval\Model;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Error\TlaError;
use TlaPhp\Php\PhpCommand;
use TlaPhp\Php\Start\StartCommand;
use TlaPhp\Php\TestsCommand;
use TlaPhp\Syntax\AstPrinter;
use TlaPhp\Syntax\Parser;
use TlaPhp\Value\Values;

/**
 * The `tla` command.
 *
 * Exit codes follow TLC: 0 success, 1 bad command line, 10 an ASSUME that
 * does not hold, 11 deadlock, 12 an invariant violated, 13 a property violated, 14 a failed
 * Assert, 75 an evaluation error, 76 an invariant that fails to evaluate,
 * 150 a module that does not parse, 151 a bad configuration, 255 any other error.
 */
final class Application
{
    public const string VERSION = '0.1.2';

    private const string USAGE = <<<'TEXT'
        Usage:
          tla check Spec.tla [-config Model.cfg] [-deadlock] [-workers N|auto] [-seed N] [-memory 4G]
                    [-simulate|-generate [num=N]] [-depth N]
                                                 Model check Spec.tla, like TLC. -deadlock
                                                 turns off deadlock checking, as in TLC;
                                                 -workers runs N processes (auto: one per
                                                 core), with the same result as one;
                                                 -seed repeats the random choices of a run;
                                                 -memory sets PHP's memory limit (4G);
                                                 -simulate checks N random behaviors, of
                                                 -depth steps (100), instead of every state
                    [-coverage minutes]          Say how often each action happened and each
                                                 expression was evaluated, and warn of actions
                                                 that never happened
                    [-checkpoint minutes] [-recover directory] [-metadir directory]
                                                 Save the search every so many minutes, and go
                                                 on from there; -metadir is where (states/)
                    [-continue] [-dfid N] [-lncheck default|final|off] [-maxSetSize N]
                    [-inv expression] [-invlevel N] [-postCondition Module!Operator]
                                                 Go on after an error; search depth first up to
                                                 N states deep; leave out temporal properties;
                                                 refuse larger sets; check more than the .cfg
                    [-difftrace] [-view] [-terse] [-nowarning] [-tool] [-userFile file]
                    [-dump [dot[,options]] file] [-dumpTrace json|tla file]
                    [-generateSpecTE] [-teSpecOutDir directory] [-loadTrace json file]
                                                 What is printed, and the states or the
                                                 counterexample in a file, also as a
                                                 specification, or one to follow. The options of
                                                 TLC that change nothing here are accepted
          tla prove Spec.tla [--theorem Name] [--timeout seconds] [--workers N|auto] [--verbose]
                                                 Check the proofs of a module, step by step,
                                                 like TLAPM; exits with 3 when a step is not
                                                 proved; `tla prove` alone lists every option
          tla php File.php [--class Name] [--json] [--write directory] [--stuck] [--workers N|auto]
                    [--github]
                                                 Translate a PHP class to TLA+ and check its
                                                 #[Invariant] methods, or run its code when it
                                                 has no exact translation; --write saves the
                                                 specification instead; --stuck also reports
                                                 a state where every call throws; --github
                                         shows problems in GitHub Actions
                                                 (--workers are processes of this computer;
                                                 #[Scenario(workers: 2)] are those of the queue)
          tla php <File.php | directory> [--class Name] [--json] [--isolation LEVEL] [--crashes N]
                    [--redeliveries N] [--failures N] [--serial] [--max-states N]
                    [--max-seconds N] [--database mysql|postgres] [--project DIR]
                                                 Run classes with #[Scenario]: the requests,
                                                 commands and jobs of an application, in every
                                                 order, on a model of its database and queue
          tla doctor [DIR] [--all] [--json]      Say what `tla php` makes of an application (its
                                                 framework, database and tables), and which
                                                 methods to look at first
          tla routes [TEXT] [--project DIR] [--all] [--json]
                                                 List what an application answers to, asked from
                                                 its own router, those where two requests at the
                                                 same time may matter first
          tla new 'POST /coupons/{code}/redeem' [--project DIR] [--output FILE | --stdout]
                                                 Write a scenario that sends a request twice at
                                                 the same time, and say what it answers
          tla new 'App\Service\Checkout::pay' [--project DIR] [--output FILE | --stdout]
                                                 Write a first scenario for a method
          tla tests [PATH] [--filter TEXT] [--all] [--project DIR] [--json]
                                                 Run the tests of a Laravel application up to each
                                                 request that may change something, and send that
                                                 request twice at the same time, in every order
          tla skill [DIR] [--force] [--stdout]   Install the skill for coding agents in a project
          tla docs [page]                        List the pages of the manual, or print one
          tla parse <Spec.tla | Model.cfg>...   Parse files and print their syntax tree
          tla eval '<expression>'                Evaluate a constant expression
          tla eval Spec.tla [Model.cfg] '<expression>'
                                                 Evaluate an expression in a module's scope,
                                                 with constants from its .cfg
          tla --version
          tla --help

        tla check covers invariants, deadlock, action and temporal properties
        with fairness, constraints, VIEW, SYMMETRY, ALIAS and POSTCONDITION.

        TEXT;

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
        $command = array_intersect(['--help', '-h'], $arguments) !== [] ? '--help' : ($arguments[0] ?? '--help');
        return match ($command) {
            '--help', '-h', 'help' => $this->write($this->stdout, self::USAGE, 0),
            '--version', '-v' => $this->write($this->stdout, 'tla-php ' . self::VERSION . "\n", 0),
            'parse' => $this->parse(array_slice($arguments, 1)),
            'eval' => $this->evaluate(array_slice($arguments, 1)),
            'check' => (new CheckCommand($this->stdout, $this->stderr))->run(array_slice($arguments, 1)),
            'prove' => (new ProveCommand($this->stdout, $this->stderr))->run(array_slice($arguments, 1)),
            'doctor' => (new StartCommand($this->stdout, $this->stderr))->doctor(array_slice($arguments, 1)),
            'routes' => (new StartCommand($this->stdout, $this->stderr))->routes(array_slice($arguments, 1)),
            'new' => (new StartCommand($this->stdout, $this->stderr))->create(array_slice($arguments, 1)),
            'tests' => (new TestsCommand($this->stdout, $this->stderr))->run(array_slice($arguments, 1)),
            'skill' => (new ManualCommand($this->stdout, $this->stderr))->install(array_slice($arguments, 1)),
            'docs' => (new ManualCommand($this->stdout, $this->stderr))->print(array_slice($arguments, 1)),
            'php' => (new PhpCommand($this->stdout, $this->stderr))->run(array_slice($arguments, 1)),
            default => $this->write($this->stderr, "Unknown command `{$command}`.\n\n" . self::USAGE, 1),
        };
    }

    /** @param list<string> $files */
    private function parse(array $files): int
    {
        if ($files === []) {
            return $this->write($this->stderr, "tla parse needs at least one file.\n", 1);
        }
        foreach ($files as $file) {
            $source = @file_get_contents($file);
            $isConfig = str_ends_with($file, '.cfg');
            if ($source === false) {
                return $this->write($this->stderr, "Cannot read {$file}\n", $isConfig ? 151 : 255);
            }
            try {
                $output = $isConfig
                    ? json_encode(ConfigParser::parse($source, $file), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                    : AstPrinter::print(Parser::parseModule($source, $file));
            } catch (TlaError $error) {
                return $this->write($this->stderr, $error->getMessage() . "\n", $error->getExitCode());
            }
            fwrite($this->stdout, $output . "\n");
        }
        return 0;
    }

    /** @param list<string> $arguments */
    private function evaluate(array $arguments): int
    {
        $expression = array_pop($arguments);
        if ($expression === null || count($arguments) > 2) {
            return $this->write($this->stderr, "Usage: tla eval [Spec.tla [Model.cfg]] '<expression>'\n", 1);
        }
        $output = function (string $text): void {
            fwrite($this->stdout, $text . "\n");
        };
        try {
            if ($arguments === []) {
                $source = "---- MODULE Eval ----\nEXTENDS Integers, Sequences, FiniteSets, TLC, Bags\n====";
                $model = new Model(Parser::parseModule($source, '<eval>'), null, [], $output);
            } else {
                $model = Model::load($arguments[0], $arguments[1] ?? null, $output);
                $model->checkAssumptions();
            }
            fwrite($this->stdout, Values::format($model->evaluate($expression)) . "\n");
        } catch (TlaError $error) {
            return $this->write($this->stderr, $error->getMessage() . "\n", $error->getExitCode());
        }
        return 0;
    }

    public static function countCores(): int
    {
        $cpuinfo = @file_get_contents('/proc/cpuinfo');
        if (is_string($cpuinfo) && preg_match_all('/^processor\s*:/m', $cpuinfo) > 0) {
            return preg_match_all('/^processor\s*:/m', $cpuinfo);
        }
        $count = function_exists('shell_exec') ? @shell_exec('sysctl -n hw.ncpu 2>/dev/null') : null;
        return is_string($count) && (int) $count > 0 ? (int) $count : 1;
    }

    /** @param resource $stream */
    private function write($stream, string $text, int $exitCode): int
    {
        fwrite($stream, $text);
        return $exitCode;
    }
}
