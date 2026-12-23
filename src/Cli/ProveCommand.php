<?php

declare(strict_types=1);

namespace TlaPhp\Cli;

use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaError;
use TlaPhp\Eval\Model;
use TlaPhp\Proof\ExternalSolver;
use TlaPhp\Proof\Obligation;
use TlaPhp\Proof\ObligationGenerator;
use TlaPhp\Proof\ProofCache;
use TlaPhp\Proof\ProofChecker;
use TlaPhp\Proof\Verdict;
use TlaPhp\Syntax\Parser;

/** `tla prove Spec.tla`: checks the proofs of a module. */
final readonly class ProveCommand
{
    private const string USAGE = <<<'TEXT'
        Usage: tla prove Spec.tla [options]
          --theorem Name        only the proof of this theorem
          --line N, --line N-M  only the step at this line, or those that begin between two
          --timeout S           seconds for each way of proving an obligation (10)
          --stretch F           multiplies that time, as for a slower computer
          --workers N|auto      how many obligations to check at the same time (1)
          --method a,b          ways to use, of search, temporal and solver (all); implies --nofp
          --solver 'command'    ask this SMT solver what is not proved otherwise, as 'z3 -smt2'
          --summary             count the steps of each theorem, and prove nothing
          --strict              a missing or OMITTED proof is an error, which it always is here
          --verbose             list what is proved too
          --nofp                do not use what earlier runs proved, nor save it
          --cleanfp             forget what earlier runs proved of this module
          --cache-dir DIR       where that is kept (.tlacache, beside the module)

        TEXT;
    /** Some obligation was not proved. */
    private const int UNPROVED = 3;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(private mixed $stdout, private mixed $stderr)
    {
    }

    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        $path = null;
        $only = null;
        $seconds = 10.0;
        $workers = 1;
        $isVerbose = false;
        $isSummary = false;
        $stretch = 1.0;
        $lines = null;
        $methods = ProofChecker::METHODS;
        $solver = null;
        $usesCache = true;
        $isCleaned = false;
        $cacheDirectory = null;
        for ($i = 0; $i < count($arguments); $i++) {
            $argument = $arguments[$i];
            if (str_starts_with($argument, '--') && str_contains($argument, '=')) {
                [$argument, $value] = explode('=', $argument, 2);
                array_splice($arguments, $i, 1, [$argument, $value]);
            }
            switch ($argument) {
                case '--theorem':
                    $only = $arguments[++$i] ?? '';
                    break;
                case '--timeout':
                    $seconds = (float) ($arguments[++$i] ?? 0);
                    if ($seconds <= 0) {
                        return $this->fail("--timeout needs a number of seconds.\n");
                    }
                    break;
                case '--workers':
                    $value = $arguments[++$i] ?? '';
                    $workers = $value === 'auto' ? Application::countCores() : (int) $value;
                    if ($workers < 1) {
                        return $this->fail("--workers needs a number or auto.\n");
                    }
                    break;
                case '--verbose':
                    $isVerbose = true;
                    break;
                case '--summary':
                    $isSummary = true;
                    break;
                case '--strict':
                    break;
                case '--stretch':
                    $stretch = (float) ($arguments[++$i] ?? 0);
                    if ($stretch <= 0) {
                        return $this->fail("--stretch needs a number above zero.\n");
                    }
                    break;
                case '--line':
                    if (preg_match('/^(\d+)(?:-(\d+))?$/', $arguments[++$i] ?? '', $match) !== 1) {
                        return $this->fail("--line needs a line, or two as 10-20.\n");
                    }
                    $lines = [(int) $match[1], isset($match[2]) ? (int) $match[2] : null];
                    break;
                case '--method':
                    $methods = explode(',', $arguments[++$i] ?? '');
                    // What another way proved would say nothing of these.
                    $usesCache = false;
                    if (array_diff($methods, ProofChecker::METHODS) !== []) {
                        return $this->fail('--method needs some of ' . implode(', ', ProofChecker::METHODS) . ", with commas.\n");
                    }
                    break;
                case '--solver':
                    $command = trim($arguments[++$i] ?? '');
                    if ($command === '') {
                        return $this->fail("--solver needs a command, as 'z3 -smt2'.\n");
                    }
                    $solver = new ExternalSolver($command);
                    break;
                case '--nofp':
                    $usesCache = false;
                    break;
                case '--cleanfp':
                    $isCleaned = true;
                    break;
                case '--cache-dir':
                    $cacheDirectory = $arguments[++$i] ?? '';
                    if ($cacheDirectory === '') {
                        return $this->fail("--cache-dir needs a directory.\n");
                    }
                    break;
                default:
                    if ($path !== null || str_starts_with($argument, '-')) {
                        return $this->fail(self::USAGE);
                    }
                    $path = $argument;
            }
        }
        if ($path === null) {
            return $this->fail(self::USAGE);
        }
        try {
            $started = microtime(true);
            [$module, $obligations] = $this->read($path);
            if ($only !== null) {
                $obligations = array_values(array_filter($obligations, static fn (Obligation $obligation) => explode(' ', $obligation->name)[0] === $only));
            }
            if ($obligations === []) {
                return $this->fail($only === null ? "{$module} has no theorems.\n" : "{$module} has no theorem {$only}.\n");
            }
            if ($lines !== null) {
                $obligations = self::chooseLines($obligations, $lines[0], $lines[1]);
                if ($obligations === []) {
                    return $this->fail("{$module} has no step to prove there.\n");
                }
            }
            if ($isSummary) {
                return $this->summarize($obligations);
            }
            $cache = null;
            $file = ($cacheDirectory ?? dirname($path) . '/.tlacache') . "/{$module}.proved";
            if ($isCleaned) {
                (new ProofCache($file))->clear();
            }
            if ($usesCache) {
                $cache = new ProofCache($file, $solver->command ?? '');
            }
            return $this->prove($obligations, new ProofChecker($seconds * $stretch, $workers, $methods, $solver, $cache), $isVerbose, $started);
        } catch (TlaError $error) {
            fwrite($this->stderr, $error->getMessage() . "\n");
            return $error->getExitCode();
        }
    }

    private function fail(string $message): int
    {
        fwrite($this->stderr, $message);
        return 1;
    }

    /** @return array{string, list<Obligation>} the name of the module and what its proofs need */
    private function read(string $path): array
    {
        $source = @file_get_contents($path);
        if ($source === false) {
            throw new TlaConfigError("Cannot read {$path}");
        }
        if (ini_get('memory_limit') !== '-1') {
            ini_set('memory_limit', '2G');
        }
        $module = Parser::parseModule($source, $path, true);
        $model = new Model($module, null, [dirname($path)], null, true);
        return [$module->name, (new ObligationGenerator($model))->generate()];
    }

    /**
     * The obligations that begin between two lines, or with one line only, those of the step that it is in.
     *
     * @param list<Obligation> $obligations
     * @return list<Obligation>
     */
    private static function chooseLines(array $obligations, int $first, ?int $last): array
    {
        if ($last === null) {
            $before = array_filter(array_map(static fn (Obligation $obligation) => $obligation->span->line, $obligations), static fn (int $line) => $line <= $first);
            $first = $last = $before === [] ? 0 : max($before);
        }
        return array_values(array_filter($obligations, static fn (Obligation $obligation) => $obligation->span->line >= $first && $obligation->span->line <= $last));
    }

    /** @param list<Obligation> $obligations */
    private function summarize(array $obligations): int
    {
        $theorems = [];
        foreach ($obligations as $obligation) {
            $name = preg_match('/^theorem \d+|^\S+/', $obligation->name, $match) === 1 ? $match[0] : $obligation->name;
            $kind = $obligation->goal !== null ? 'to prove' : ($obligation->isOmitted ? Verdict::Omitted->value : 'without a proof that can be checked');
            $theorems[$name][$kind] = ($theorems[$name][$kind] ?? 0) + 1;
        }
        $totals = [];
        foreach ($theorems as $name => $counts) {
            fwrite($this->stdout, "{$name}: " . self::list($counts) . "\n");
            foreach ($counts as $kind => $count) {
                $totals[$kind] = ($totals[$kind] ?? 0) + $count;
            }
        }
        fwrite($this->stdout, count($theorems) . ' theorems, ' . count($obligations) . ' obligations: ' . self::list($totals) . ". Nothing was proved.\n");
        return 0;
    }

    /** @param array<string, int> $counts */
    private static function list(array $counts): string
    {
        return implode(', ', array_map(static fn (string $name, int $count) => "{$count} {$name}", array_keys($counts), $counts));
    }

    /** @param list<Obligation> $obligations */
    private function prove(array $obligations, ProofChecker $checker, bool $isVerbose, float $started): int
    {
        $counts = array_fill_keys(array_map(static fn (Verdict $verdict) => $verdict->value, Verdict::cases()), 0);
        $verdicts = [];
        $checker->checkAll($obligations, function (int $index, Verdict $verdict) use (&$verdicts, &$counts): void {
            $verdicts[$index] = $verdict;
            $counts[$verdict->value]++;
        });
        foreach ($obligations as $index => $obligation) {
            $verdict = $verdicts[$index];
            if ($verdict === Verdict::Proved && !$isVerbose) {
                continue;
            }
            $problem = $obligation->problem === null ? '' : ": {$obligation->problem}";
            fwrite($this->stdout, "{$obligation->span}: {$obligation->name}: {$verdict->value}{$problem}\n");
            if ($obligation->goal !== null && $verdict !== Verdict::Proved && $verdict !== Verdict::Solved) {
                foreach ($obligation->facts as $fact) {
                    fwrite($this->stdout, '    ASSUME ' . self::shorten((string) $fact->formula) . "\n");
                }
                fwrite($this->stdout, '    PROVE  ' . self::shorten((string) $obligation->goal) . "\n");
            }
        }
        $total = count($obligations);
        $known = $checker->known === 0 ? '' : " ({$checker->known} by an earlier run)";
        fwrite($this->stdout, "{$total} obligations: " . self::list(array_filter($counts)) . $known . sprintf(". Finished in %.1fs.\n", microtime(true) - $started));
        return $counts[Verdict::Proved->value] + $counts[Verdict::Solved->value] === $total ? 0 : self::UNPROVED;
    }

    private static function shorten(string $formula): string
    {
        $formula = preg_replace(['/~\d+/', '/\b[0-3]of instance\b/'], ['', 'of instance'], $formula);
        return strlen($formula) > 400 ? mb_strcut($formula, 0, 400) . '...' : $formula;
    }
}
