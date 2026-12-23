<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TlaPhp\Scripts\CiRules;

require_once __DIR__ . '/../../scripts/lib/ci-rules.php';

/** scripts/ci-jobs.php leaves a job of ci.yml out only when a change cannot affect it. */
final class CiJobsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';
    private const array PHP = ['mysql', 'postgres', 'symfony', 'laravel', 'plain', 'frameworks'];

    private ?string $repository = null;

    protected function tearDown(): void
    {
        if ($this->repository !== null) {
            exec('rm -rf -- ' . escapeshellarg($this->repository));
            $this->repository = null;
        }
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function provideChanges(): iterable
    {
        yield 'nothing is known' => [[], CiRules::JOBS];
        yield 'documentation' => [['README.md', 'docs/frameworks/yii.md', 'site/examples/Cart.php', 'bug-hunt/bugs.json', 'llms.txt'], []];
        yield 'the interpreter' => [['src/Php/Run/Interpreter.php', 'stubs/php.php'], ['test', 'action', ...self::PHP]];
        yield 'the prover' => [['src/Proof/Prover/Search.php'], ['test', 'corpus']];
        yield 'the evaluator' => [['src/Eval/Evaluator.php'], CiRules::JOBS];
        yield 'one test' => [['tests/Php/DiskTest.php'], ['test']];
        yield 'one application' => [['tests/fixtures/apps/symfony-shop/src/Kernel.php'], ['test', 'symfony']];
        yield 'one comparison' => [['scripts/compare-with-postgres.php'], ['test', 'postgres']];
        yield 'two areas' => [['src/Proof/Term.php', 'docs/proofs.md', 'scripts/run-on-symfony.php'], ['test', 'corpus', 'symfony']];
        yield 'the workflow' => [['.github/workflows/ci.yml'], CiRules::JOBS];
        yield 'the rules' => [['scripts/lib/ci-rules.php'], CiRules::JOBS];
        yield 'the dependencies' => [['README.md', 'composer.json'], CiRules::JOBS];
        yield 'a new directory' => [['lib/New.php'], CiRules::JOBS];
        yield 'a new part of src' => [['src/New/Thing.php'], CiRules::JOBS];
        yield 'a new script' => [['scripts/compare-with-sqlite.php'], CiRules::JOBS];
        yield 'markdown below an unknown directory' => [['lib/notes.md'], CiRules::JOBS];
    }

    /**
     * @param list<string> $paths
     * @param list<string> $jobs
     */
    #[DataProvider('provideChanges')]
    public function testSelectsTheJobs(array $paths, array $jobs): void
    {
        self::assertSame($jobs, CiRules::select($paths));
    }

    public function testKnowsEveryJobOfTheWorkflow(): void
    {
        $jobs = self::readJobs();
        self::assertEqualsCanonicalizing(['changes', ...CiRules::JOBS], array_keys($jobs));
        foreach (CiRules::JOBS as $job) {
            self::assertStringContainsString("      {$job}: \${{ steps.jobs.outputs.{$job} }}\n", $jobs['changes']);
            self::assertStringContainsString("    needs: changes\n", $jobs[$job], $job);
            // Left out only for the word `false`, so that all runs when `changes` fails.
            $condition = $job === 'test' ? '    if: ${{ !cancelled() }}' : "    if: \${{ !cancelled() && needs.changes.outputs.{$job} != 'false'";
            self::assertStringContainsString($condition, $jobs[$job], $job);
        }
        foreach (CiRules::DOCS_TESTS as $file) {
            self::assertStringContainsString("vendor/bin/phpunit {$file}", $jobs['test']);
        }
    }

    /** The scripts and tests that a job runs, and the files that those name, affect that job. */
    public function testEveryJobRunsForWhatItLoads(): void
    {
        foreach (self::readJobs() as $job => $text) {
            if ($job === 'changes' || $job === 'test') {
                continue;
            }
            preg_match_all('~(?<![\w/])(?:scripts|tests)/[\w./-]*\w~', $text, $match);
            $files = array_values(array_unique($match[0]));
            for ($i = 0; $i < count($files); $i++) {
                $path = $files[$i];
                self::assertContains($job, CiRules::jobsFor(is_dir(self::ROOT . "/{$path}") ? "{$path}/x" : $path), "{$job} loads {$path}");
                if (is_file(self::ROOT . "/{$path}") && str_ends_with($path, '.php')) {
                    $files = array_values(array_unique([...$files, ...self::findLoaded($path)]));
                }
            }
        }
    }

    /** Why a change of the interpreter can leave out the corpus and TLC, and one of the prover almost all. */
    public function testThePartsThatAreSkippedForAreNotLoaded(): void
    {
        $wrong = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen(self::ROOT . '/'));
            $text = (string) file_get_contents($file->getPathname());
            // bin/tla reaches the others through Application, which loads each only for its own command.
            foreach (['Php', 'Api', 'Host', 'Tla', 'Proof', 'PHPUnit'] as $part) {
                // The interface for programs is left out for the same jobs as the interpreter, so those two may load each other.
                $isApi = preg_match('~^src/(Php/|Api/|Host\.php|Tla\.php)~', $path) === 1 && in_array($part, ['Php', 'Api', 'Host', 'Tla'], true);
                if (!$isApi && !str_starts_with($path, "src/{$part}/") && !in_array($path, ['src/Cli/Application.php', 'src/Cli/ProveCommand.php'], true)
                    && preg_match("/TlaPhp\\\\{$part}\\b/", $text) === 1) {
                    $wrong[] = "{$path} loads src/{$part}";
                }
            }
        }
        foreach (['parse-corpus', 'check-corpus', 'fuzz-prover', 'compare-with-tlc', 'compare-values-with-tlc', 'lib/models', 'lib/coverage', 'lib/check-with-all-lines'] as $script) {
            if (preg_match('/TlaPhp\\\\(Php|PHPUnit|Api|Host|Tla)\\b/', (string) file_get_contents(self::ROOT . "/scripts/{$script}.php")) === 1) {
                $wrong[] = "scripts/{$script}.php loads src/Php";
            }
        }
        self::assertSame([], $wrong);
    }

    /** A test that reads the documentation has to run when only that changed. */
    public function testTheTestsThatReadTheDocumentationAreListed(): void
    {
        $readers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/tests', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen(self::ROOT . '/'));
            if (str_ends_with($path, 'Test.php') && !str_starts_with($path, 'tests/fixtures/') && $path !== 'tests/Scripts/CiJobsTest.php'
                && preg_match("~/\\.\\./(docs|skills|site|bug-hunt|llms|[\\w-]+\\.md)|/(docs|skills|site)/[\\w*-]|tla\\('(docs|skill)'~", (string) file_get_contents($file->getPathname())) === 1) {
                $readers[] = $path;
            }
        }
        self::assertSame([], array_values(array_diff($readers, CiRules::DOCS_TESTS)));
    }

    public function testComparesWithTheLastRunThatSucceeded(): void
    {
        $green = $this->commit('src/Eval/Evaluator.php');
        $this->commit('src/Proof/Term.php');
        $this->commit('docs/proofs.md');
        // The changes of the commit between are not lost, though only the last one was pushed now.
        self::assertSame(['test', 'corpus'], $this->start(['GITHUB_EVENT_NAME' => 'push'], $green));
    }

    public function testRunsEverythingWhenTheBaseIsNotKnown(): void
    {
        $this->commit('README.md');
        $green = $this->commit('docs/ci.md');
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push'], $green . '~1'), 'not the name of a commit');
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push'], null), 'GitHub does not answer');
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push'], ''), 'no run succeeded');
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push'], str_repeat('a', 40)), 'gone after a forced push');
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'workflow_dispatch'], $green));
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push', 'GITHUB_REF' => 'refs/tags/v1.0.0'], $green));
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push', 'RUN_ALL' => 'true'], $green));
        self::assertSame(CiRules::JOBS, $this->start(['GITHUB_EVENT_NAME' => 'push'], $this->git('rev-parse HEAD')), 'the same commit again');
    }

    public function testComparesAPullRequestWithItsMergeBase(): void
    {
        $this->commit('README.md');
        $this->git('checkout -q -b change');
        $head = $this->commit('src/Proof/Term.php');
        $this->git('checkout -q main');
        $base = $this->commit('src/Eval/Evaluator.php');
        $environment = ['GITHUB_EVENT_NAME' => 'pull_request', 'PR_BASE' => $base, 'PR_HEAD' => $head];
        self::assertSame(['test', 'corpus'], $this->start($environment, null));
        self::assertSame(CiRules::JOBS, $this->start(['PR_BASE' => str_repeat('a', 40)] + $environment, null));
    }

    /** @return array<string, string> the text of each job of ci.yml, by its name */
    private static function readJobs(): array
    {
        $text = (string) file_get_contents(self::ROOT . '/.github/workflows/ci.yml');
        $parts = preg_split('/^  ([\w-]+):\n/m', substr($text, (int) strpos($text, "\njobs:\n")), -1, PREG_SPLIT_DELIM_CAPTURE);
        $jobs = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            // A comment before a job belongs to it, not to the one that it follows.
            $jobs[$parts[$i]] = (string) preg_replace('/^\s*#.*$/m', '', $parts[$i + 1]);
        }
        return $jobs;
    }

    /** @return list<string> the files and directories of the repository that a PHP file names */
    private static function findLoaded(string $path): array
    {
        $text = (string) file_get_contents(self::ROOT . "/{$path}");
        $found = [];
        preg_match_all("~(dirname\\(__DIR__\\)|__DIR__) \\. '(/[^'{}*]+)'~", $text, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $from, $to]) {
            $directory = dirname((string) realpath(self::ROOT . "/{$path}"));
            $found[] = realpath(($from === '__DIR__' ? $directory : dirname($directory)) . $to);
        }
        preg_match_all('/^use TlaPhp\\\\Tests\\\\([\w\\\\]+);/m', $text, $matches);
        foreach ($matches[1] as $class) {
            $found[] = realpath(self::ROOT . '/tests/' . str_replace('\\', '/', $class) . '.php');
        }
        $root = realpath(self::ROOT) . '/';
        $files = [];
        foreach (array_filter($found) as $file) {
            $name = substr($file, strlen($root));
            // Directories that hold what several jobs use are only the way to it.
            if (preg_match('~^(scripts|tests)/~', $name) === 1 && !in_array($name, ['tests/fixtures/apps', 'tests/fixtures/scenarios'], true)) {
                $files[] = $name;
            }
        }
        return $files;
    }

    private function git(string $arguments): string
    {
        if ($this->repository === null) {
            $this->makeRepository();
        }
        exec('git -C ' . escapeshellarg($this->repository) . " -c user.name=ci -c user.email=ci@example.com -c commit.gpgsign=false -c core.hooksPath=/dev/null {$arguments} 2>&1", $lines, $status);
        self::assertSame(0, $status, implode("\n", $lines));
        return implode("\n", $lines);
    }

    /** A repository of its own, with the script in it. */
    private function makeRepository(): void
    {
        $this->repository = sys_get_temp_dir() . '/tla-ci-' . bin2hex(random_bytes(6));
        mkdir("{$this->repository}/scripts/lib", 0777, true);
        foreach (['ci-jobs.php', 'lib/ci-rules.php'] as $file) {
            copy(self::ROOT . "/scripts/{$file}", "{$this->repository}/scripts/{$file}");
        }
        $this->git('init -q -b main');
    }

    /** @return string the new commit, which changes this file */
    private function commit(string $file): string
    {
        if ($this->repository === null) {
            $this->makeRepository();
        }
        is_dir(dirname("{$this->repository}/{$file}")) || mkdir(dirname("{$this->repository}/{$file}"), 0777, true);
        file_put_contents("{$this->repository}/{$file}", bin2hex(random_bytes(6)));
        $this->git('add -- ' . escapeshellarg($file));
        $this->git('commit -q -m change');
        return $this->git('rev-parse HEAD');
    }

    /**
     * @param array<string, string> $environment
     * @param string|null $green what `gh` answers, or null when it fails
     * @return list<string> the jobs whose output is `true`
     */
    private function start(array $environment, ?string $green): array
    {
        $gh = "{$this->repository}/.git/gh";
        file_put_contents($gh, "#!/bin/sh\n" . ($green === null ? "exit 1\n" : "printf '%s\\n' " . escapeshellarg($green) . "\n"));
        chmod($gh, 0755);
        $output = "{$this->repository}/.git/output";
        @unlink($output);
        $environment += ['GITHUB_REF' => 'refs/heads/main', 'GITHUB_REPOSITORY' => 'a/b', 'GITHUB_SHA' => $this->git('rev-parse HEAD'),
            'GITHUB_OUTPUT' => $output, 'RUN_ALL' => '', 'PR_BASE' => '', 'PR_HEAD' => ''];
        $process = proc_open([PHP_BINARY, 'scripts/ci-jobs.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->repository,
            ['PATH' => "{$this->repository}/.git:" . getenv('PATH'), 'XDEBUG_MODE' => 'off'] + $environment + getenv());
        self::assertIsResource($process);
        $said = stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), (string) $said);
        preg_match_all('/^(\w+)=(true|false)$/m', (string) file_get_contents($output), $match);
        self::assertSame(CiRules::JOBS, $match[1]);
        return array_values(array_filter($match[1], static fn (int $i) => $match[2][$i] === 'true', ARRAY_FILTER_USE_KEY));
    }
}
