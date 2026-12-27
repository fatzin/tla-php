<?php

declare(strict_types=1);

namespace TlaPhp\Scripts;

/**
 * Which jobs of .github/workflows/ci.yml a change can affect. scripts/ci-jobs.php asks it, and
 * tests/Scripts/CiJobsTest.php checks it against what the jobs run.
 *
 * A path that no rule names affects every job: composer.json, ci.yml, these rules, bin/tla, modules/, most of src/ and
 * whatever is new. A rule may leave a job out only when nothing that the job runs loads the path.
 */
final class CiRules
{
    /**
     * The jobs that can be left out. `test` stands for the whole test suite: without it, the job still runs DOCS_TESTS,
     * so that a check that the repository requires is never missing.
     */
    public const array JOBS = ['test', 'action', 'corpus', 'tlc', 'mysql', 'postgres', 'symfony', 'laravel', 'plain', 'frameworks'];

    /** The tests that read the documentation or the website. They run for every change. */
    public const array DOCS_TESTS = ['tests/DocsTest.php', 'tests/Cli/ManualCommandTest.php', 'tests/Api/ApiDocsTest.php', 'tests/Api/TlaTest.php', 'tests/Php/WithoutFibersTest.php'];

    /** The jobs that run PHP code, with `tla php` or with the models of the databases. */
    private const array PHP_JOBS = ['mysql', 'postgres', 'symfony', 'laravel', 'plain', 'frameworks'];

    /**
     * The first pattern that matches says which jobs a path affects. One that ends in `/` is a directory with all that
     * is in it; in any other, `*` stands for part of one name.
     *
     * @return array<string, list<string>>
     */
    private static function rules(): array
    {
        return [
            // Documentation, the website and the reports of bugs: DOCS_TESTS follow their links and run their examples.
            'docs/' => [],
            'skills/' => [],
            'site/' => [],
            'bug-hunt/' => [],
            '*.md' => [],
            'llms.txt' => [],
            'LICENSE' => [],
            '.gitignore' => [],
            '.github/workflows/pages.yml' => [],

            // `tla check` loads nothing of these, and neither do the parser and the prover. The test checks it.
            'src/Php/' => ['test', 'action', ...self::PHP_JOBS],
            'stubs/' => ['test', 'action', ...self::PHP_JOBS],
            // The interface for programs: `tla php` is built on it, and `tla check` is not.
            'src/Api/' => ['test', 'action', ...self::PHP_JOBS],
            'src/Host.php' => ['test', 'action', ...self::PHP_JOBS],
            'src/Tla.php' => ['test', 'action', ...self::PHP_JOBS],
            // Only `tla prove` and the fuzzer load the prover.
            'src/Proof/' => ['test', 'corpus'],
            'src/Cli/ProveCommand.php' => ['test', 'corpus'],
            // For the tests of those who use TLA-PHP.
            'src/PHPUnit/' => ['test'],

            'action.yml' => ['test', 'action'],
            'bin/tla-action' => ['test', 'action'],

            'scripts/parse-corpus.php' => ['test', 'corpus'],
            'scripts/check-corpus.php' => ['test', 'corpus'],
            'scripts/fuzz-prover.php' => ['test', 'corpus'],
            'scripts/lib/models.php' => ['test', 'corpus', 'tlc'],
            'scripts/lib/coverage.php' => ['test', 'tlc'],
            'scripts/lib/check-with-all-lines.php' => ['test', 'tlc'],
            'scripts/compare-with-tlc.php' => ['test', 'tlc'],
            'scripts/compare-values-with-tlc.php' => ['test', 'tlc'],
            'scripts/compare-with-mysql.php' => ['test', 'mysql'],
            'scripts/run-on-laravel.php' => ['test', 'mysql'],
            'scripts/compare-with-postgres.php' => ['test', 'postgres'],
            'scripts/run-on-symfony.php' => ['test', 'symfony'],
            'scripts/lib/SymfonyAnswers.php' => ['test', 'symfony'],
            'scripts/run-on-laravel-app.php' => ['test', 'laravel'],
            'scripts/lib/LaravelAnswers.php' => ['test', 'laravel'],
            'scripts/run-on-plain-app.php' => ['test', 'plain', 'frameworks'],
            'scripts/lib/PlainAnswers.php' => ['test', 'plain', 'frameworks'],
            'scripts/make-framework-apps.php' => ['test', 'frameworks'],
            // Run by hand, or by the tests.
            'scripts/test-in-parts.sh' => ['test'],
            'scripts/check-phpt.php' => ['test'],
            'scripts/lib/phpt.php' => ['test'],
            'scripts/assume-corpus.php' => ['test'],
            'scripts/bench.php' => ['test'],
            'scripts/check-proofs.php' => ['test'],
            'scripts/compare-stubs.php' => ['test'],

            // What the comparisons take from the tests.
            'tests/Php/SimulatedSchedule.php' => ['test', 'mysql', 'postgres'],
            'tests/Php/SymfonyAppTest.php' => ['test', 'symfony'],
            'tests/Php/LaravelAppTest.php' => ['test', 'laravel'],
            'tests/Php/ProjectTestsTest.php' => ['test', 'laravel'],
            'tests/Php/PlainAppTest.php' => ['test', 'plain'],
            'tests/Php/FrameworkAppsTest.php' => ['test', 'frameworks'],
            'tests/Php/RoutesTest.php' => ['test', 'laravel', 'frameworks'],
            'tests/Php/AsksPages.php' => ['test', 'plain', 'frameworks'],
            'tests/fixtures/apps/symfony-shop/' => ['test', 'symfony'],
            'tests/fixtures/apps/laravel-shop/' => ['test', 'laravel'],
            // RoutesTest asks it too.
            'tests/fixtures/apps/plain-shop/' => ['test', 'laravel', 'plain', 'frameworks'],
            'tests/fixtures/apps/broken-console/' => ['test', 'plain'],
            'tests/fixtures/apps/frameworks/' => ['test', 'frameworks'],
            // Written with `--record`, and read by the tests.
            'tests/fixtures/mysql/' => ['test', 'mysql'],
            'tests/fixtures/postgres/' => ['test', 'postgres'],
            'tests/fixtures/scenarios/review-laravel/' => ['test', 'mysql'],
            'tests/fixtures/scenarios/locks-laravel/' => ['test', 'mysql'],
            'tests/fixtures/scenarios/fresh-laravel/' => ['test', 'mysql'],
            'tests/fixtures/php/' => ['test', 'action'],
            'tests/' => ['test'],
        ];
    }

    /** @return list<string> the jobs that a change of this file can affect, of JOBS */
    public static function jobsFor(string $path): array
    {
        foreach (self::rules() as $pattern => $jobs) {
            if (str_ends_with($pattern, '/') ? str_starts_with($path, $pattern) : fnmatch($pattern, $path, FNM_PATHNAME)) {
                return $jobs;
            }
        }
        return self::JOBS;
    }

    /**
     * @param list<string> $paths every file that was added, changed or removed
     * @return list<string> in the order of JOBS; all of them when no file changed, since then nothing is known
     */
    public static function select(array $paths): array
    {
        if ($paths === []) {
            return self::JOBS;
        }
        return array_values(array_intersect(self::JOBS, array_merge(...array_map(self::jobsFor(...), $paths))));
    }
}
