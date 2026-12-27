<?php

declare(strict_types=1);

namespace TlaPhp\Php;

use TlaPhp\Cli\CommandName;
use TlaPhp\Error\TlaError;
use TlaPhp\Php\Run\Budget;
use TlaPhp\Php\Run\Program;
use TlaPhp\Php\Run\World\Arrangement;
use TlaPhp\Php\Run\World\Explorer;
use TlaPhp\Php\Run\World\ScenarioReport;

/**
 * `tla tests`: the tests of a project say how to get its application ready and what to ask it. Each runs up to a request
 * that may change something, and that request is sent twice at the same time, in every order.
 */
final class TestsCommand
{
    private const string USAGE = 'tla tests [PATH] [--project DIR] [--filter TEXT] [--all] [--isolation LEVEL] [--database mysql|postgres] [--max-states N] [--max-seconds N] [--memory SIZE] [--json]';
    /** The scenario around each test. It names App, so that the application is the real one. */
    private const string SCENARIO = "<?php\nnamespace TlaPhp\\Tests\\OfProject;\nuse TlaPhp\\Php\\App;\nuse TlaPhp\\Php\\Attribute\\Scenario;\n#[Scenario(serial: true)]\nfinal class Twice\n{\n    public function boot(App \$app): void {}\n}\n";

    private ?string $path = null;
    private ?string $root = null;
    private ?string $filter = null;
    private bool $isWhole = false;
    private bool $isJson = false;
    /** @var array<string, string|int> */
    private array $settings = [];
    private int $maxStates = 20_000;
    private int $maxSeconds = 60;
    private string $memory = '4G';
    /** The application, which starts once for all of the tests. */
    private Explorer $explorer;
    /** How many tests of the same request are tried while the application refuses it. */
    private const int REFUSALS = 3;

    /** @var array<string, int> the requests that were tried, and how often each was refused: up to REFUSALS when it needs no other test */
    private array $tried = [];
    /** @var list<array{request: ?string, test: string, file: string, line: int, status: string, problem: ?string, report: ?ScenarioReport}> */
    private array $results = [];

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
        $problem = $this->readArguments($arguments);
        if ($problem !== null) {
            fwrite($this->stderr, "{$problem}\n");
            return 1;
        }
        $root = (string) $this->root;
        ini_set('memory_limit', $this->memory);
        Budget::$seconds = $this->maxSeconds;
        $tests = new ProjectTests($root);
        $tests->find($this->path);
        $sending = array_values(array_filter($tests->sending, fn (array $test) => $this->filter === null || stripos("{$test['class']}::{$test['method']}", $this->filter) !== false));
        $this->say(($this->filter === null ? self::count($tests->count, 'test') . ', ' : '') . self::count(count($sending), 'test') . ' that may send a request that changes something.' . ($sending === [] ? '' : ' Each request is sent twice at the same time, in every order.') . "\n");
        if ($tests->pest !== []) {
            $this->say(self::count(count($tests->pest), 'file') . " with tests of Pest left out: only classes of PHPUnit are read so far.\n");
        }
        $failure = $sending === [] ? null : $this->start($root, $tests->readEnvironment());
        if ($failure !== null) {
            fwrite($this->stderr, "The application did not start:\n  {$failure}\n");
            return 255;
        }
        foreach ($sending === [] ? [] : $this->explorer->getWarnings() as $warning) {
            $this->say("{$warning}\n");
        }
        foreach ($sending as $test) {
            $this->runTest($root, $test);
        }
        $this->sum($root);
        return $sending !== [] && array_filter($this->results, static fn (array $result) => $result['report'] !== null) === [] ? 255 : 0;
    }

    /**
     * @param array<string, string> $environment
     * @return string|null why it does not start
     */
    private function start(string $root, array $environment): ?string
    {
        try {
            $program = new Program("{$root}/tests/Twice.php", hasScenario: true, project: $root, source: self::SCENARIO);
            $program->environment = $environment;
            $this->explorer = new Explorer($program, $program->find('TlaPhp\Tests\OfProject\Twice') ?? throw new \LogicException(), $this->settings, $this->maxStates);
            return $this->explorer->prepare()?->problem;
        } catch (TlaError $error) {
            return $error->getMessage();
        }
    }

    /** @param array{class: string, method: string, file: string, line: int} $test */
    private function runTest(string $root, array $test): void
    {
        $seen = [];
        do {
            $isFound = false;
            $here = [];
            $arrangement = new Arrangement($test['class'], $test['method'], [$test['file'], $test['line']], function (string $request) use (&$here, &$seen): bool {
                $name = self::shorten($request);
                $here[$name] = ($here[$name] ?? 0) + 1;
                if ($here[$name] <= ($seen[$name] ?? 0) || !$this->isWhole && ($this->tried[$name] ?? 0) >= self::REFUSALS) {
                    return false;
                }
                $seen[$name] = ($seen[$name] ?? 0) + 1;
                return true;
            });
            $report = $problem = null;
            try {
                $report = $this->explorer->with($arrangement)->run();
            } catch (TlaError $error) {
                $problem = $error->getMessage();
            }
            unset($error);
            if (memory_get_usage() > intdiv(Budget::getMemory() ?? PHP_INT_MAX, 3)) {
                gc_collect_cycles(); // goes through all that was read of the project, so it is not for every test
                gc_mem_caches();
            }
            if ($arrangement->request !== null) {
                $isFound = true;
                $name = self::shorten($arrangement->request);
                $this->tried[$name] = $report === null || $report->alwaysRefused !== [] ? ($this->tried[$name] ?? 0) + 1 : self::REFUSALS;
            } elseif ($arrangement->isOver) {
                break;
            }
            $this->tell($root, $test, $arrangement->request, $report, $problem);
        } while ($isFound);
    }

    /** @param array{class: string, method: string, file: string, line: int} $test */
    private function tell(string $root, array $test, ?string $request, ?ScenarioReport $report, ?string $problem): void
    {
        $status = match (true) {
            $report === null => 'not run',
            $report->status === 'violation' => 'LOOK',
            $report->status === 'incomplete' => 'partly',
            $report->status !== 'ok' => 'not run',
            $report->alwaysRefused !== [] => 'refused',
            default => 'ok',
        };
        $file = str_starts_with($test['file'], "{$root}/") ? substr($test['file'], strlen($root) + 1) : $test['file'];
        $this->results[] = ['request' => $request, 'test' => "{$test['class']}::{$test['method']}", 'file' => $file, 'line' => $test['line'], 'status' => strtolower($status), 'problem' => $problem ?? $report?->problem, 'report' => $report];
        $this->say(sprintf("%-8s %s  %s:%d\n", $status, $request ?? $test['method'], $file, $test['line']));
        if ($status === 'not run') {
            $this->say('         ' . strtok((string) $problem, "\n") . "\n");
        } elseif ($status === 'partly') {
            $switches = $report->switches ?? -1;
            $this->say('         no error in ' . self::count($report->distinct ?? 0, 'state') . ($switches < 0 ? ', which are not even one after the other' : ', and in no order with ' . ($switches === 0 ? 'none cutting in on the other' : 'up to ' . self::count($switches, 'switch', 'switches') . ' from one to the other')) . "\n");
        } elseif ($status === 'refused') {
            [[$code, , $why]] = array_values($report->alwaysRefused);
            $this->say("         answered {$code} every time" . ($why === null || $why === '' ? '' : ': ' . strtok($why, "\n")) . "\n");
        } elseif ($status === 'LOOK') {
            foreach (['here' => 'in this order only', 'there' => 'only one after the other'] as $where => $words) {
                foreach (array_slice($report->differences[$where] ?? [], 0, 6) as $line) {
                    $this->say("         {$words}: " . (mb_strlen($line) > 220 ? mb_substr($line, 0, 217) . '...' : $line) . "\n");
                }
            }
            // What is the same for every test is said once, at the end.
            $this->say("\n" . (string) preg_replace('/^/m', '    ', rtrim(explode("\n\nNotes:\n", $report->toText())[0])) . "\n\n");
        }
    }

    private function sum(string $root): void
    {
        if ($this->isJson) {
            $results = array_map(static fn (array $result) => ['report' => $result['report']?->toArray()] + $result, $this->results);
            fwrite($this->stdout, json_encode(['project' => $root, 'requests' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_THROW_ON_ERROR) . "\n");
            return;
        }
        $counts = array_count_values(array_column($this->results, 'status'));
        if ($counts === []) {
            return;
        }
        $tla = CommandName::get();
        $words = ['look' => 'to look at', 'ok' => 'where the order makes no difference', 'partly' => 'where not every order was tried', 'refused' => 'that the application refused', 'not run' => 'that could not be run'];
        $lines = ['', implode(', ', array_filter(array_map(static fn (string $status, string $what) => isset($counts[$status]) ? "{$counts[$status]} {$what}" : null, array_keys($words), $words))) . '.'];
        if (isset($counts['look'])) {
            $lines[] = 'Two of the same request ended as they never do one after the other. That may be what you want: a rule of your own says so for sure.';
            $lines[] = "`{$tla} new 'POST /the/request'` writes a scenario where you can give one.";
        }
        if (isset($counts['partly'])) {
            $lines[] = "--max-states and --max-seconds try more (now {$this->maxStates} and {$this->maxSeconds} for each request).";
        }
        $notes = [];
        foreach ($this->results as $result) {
            foreach ($result['report']->notes ?? [] as $note) {
                // What came of the options is not the same for every request.
                $note = (string) preg_replace(['/ One worker takes the jobs.*$/s', '/ (No call to another system fails|Nobody called another system)[^.]*\./'], '', $note);
                $notes[$note] = ($notes[$note] ?? 0) + 1;
            }
        }
        if ($notes !== []) {
            arsort($notes);
            array_push($lines, 'Requests are not counted: the limits of ThrottleRequests are left out.', '', 'Notes:', ...array_map(static fn (string $note) => "  {$note}", array_keys($notes)));
        }
        $this->say(implode("\n", $lines) . "\n");
    }

    /** A request without what is different in each one like it: `POST /orders/7/pay` is `POST /orders/#/pay`. */
    private static function shorten(string $request): string
    {
        return (string) preg_replace(['/\?.*$/', '~(?<=/)(\d+|[0-9a-f]{8}-[0-9a-f-]{27}|[0-9a-hjkmnp-tv-z]{26})(?=/|$)~i'], ['', '#'], $request);
    }

    private static function count(int $count, string $what, ?string $many = null): string
    {
        return "{$count} " . ($count === 1 ? $what : $many ?? "{$what}s");
    }

    private function say(string $text): void
    {
        if (!$this->isJson) {
            fwrite($this->stdout, $text);
        }
    }

    /** @param list<string> $arguments */
    private function readArguments(array $arguments): ?string
    {
        for ($i = 0; $i < count($arguments); $i++) {
            $argument = $arguments[$i];
            $option = str_starts_with($argument, '-') ? '--' . ltrim($argument, '-') : '';
            if ($option === '--json') {
                $this->isJson = true;
            } elseif ($option === '--all') {
                $this->isWhole = true;
            } elseif (in_array($option, ['--project', '--filter', '--isolation', '--database', '--max-states', '--max-seconds', '--memory'], true) && isset($arguments[$i + 1])) {
                $value = $arguments[++$i];
                if (str_starts_with($option, '--max') && !ctype_digit($value)) {
                    return "{$option} needs a number.";
                }
                match ($option) {
                    '--project' => $this->root = PhpCheck::findProject($value) ?? '',
                    '--filter' => $this->filter = $value,
                    '--isolation' => $this->settings['isolation'] = strtolower(str_replace(['-', '_'], ' ', $value)),
                    '--database' => $this->settings['database'] = $value,
                    '--max-states' => $this->maxStates = (int) $value,
                    '--max-seconds' => $this->maxSeconds = (int) $value,
                    '--memory' => $this->memory = $value,
                };
            } elseif ($option === '' && $this->path === null) {
                $this->path = $argument;
            } else {
                return self::USAGE . ": unexpected {$argument}";
            }
        }
        if ($this->path !== null && !file_exists($this->path)) {
            return "There is no {$this->path}.";
        }
        for ($at = realpath($this->path ?? '.'); $this->root === null && $at !== false; $at = dirname($at)) {
            if (is_file("{$at}/composer.json")) {
                $this->root = $at;
            } elseif (dirname($at) === $at) {
                break;
            }
        }
        // `tla doctor DIR` takes the project like that.
        if ($this->path !== null && $this->root !== null && realpath($this->path) === $this->root) {
            $this->path = null;
        }
        return $this->root === null || $this->root === '' ? 'There is no composer.json here, nor above: say where the application is with --project DIR.' : null;
    }
}
