<?php

declare(strict_types=1);

/*
 * Says which jobs of .github/workflows/ci.yml have to run, by the files that changed: see scripts/lib/ci-rules.php.
 *
 *   php scripts/ci-jobs.php                    in a workflow, by the variables below
 *   php scripts/ci-jobs.php BASE [HEAD]        what a change from BASE to HEAD would run
 *
 * In a workflow it reads GITHUB_EVENT_NAME, GITHUB_REF, GITHUB_REPOSITORY, GITHUB_SHA, PR_BASE, PR_HEAD and
 * RUN_ALL, asks GitHub with `gh`, and writes `job=true` or `job=false` to GITHUB_OUTPUT.
 *
 * On main the change begins at the last run of CI there that succeeded, not at the commit before: a run that failed, or
 * that a newer push ended, leaves its changes to the next one. A successful run that left a job out is a base as good
 * as a full one. It left the job out because nothing that the job reads had changed since its own base, where, by the
 * same argument, the job passes; a change of these rules or of ci.yml runs every job. (A private repository runs the
 * comparisons only on request: after making one public, run CI once with `all`.)
 *
 * Whenever something is not known, every job runs. So does it when this script fails, as ci.yml leaves a job out only
 * for an output that says `false`.
 */

use TlaPhp\Scripts\CiRules;

require __DIR__ . '/lib/ci-rules.php';

/** @return list<string>|null the lines of what a command printed, or null when it failed */
function run(string ...$command): ?array
{
    exec(implode(' ', array_map(escapeshellarg(...), $command)), $lines, $status);
    return $status === 0 ? $lines : null;
}

/** @return array{?string, string} the commit that the change begins at, or null and why all must run */
function findBase(string $head): array
{
    $event = (string) getenv('GITHUB_EVENT_NAME');
    if (getenv('RUN_ALL') === 'true') {
        return [null, 'all jobs were asked for'];
    }
    if ($event === 'pull_request') {
        $base = run('git', 'merge-base', (string) getenv('PR_BASE'), $head)[0] ?? null;
        return [$base, $base === null ? 'the pull request has no merge base' : 'the merge base of the pull request'];
    }
    if ($event !== 'push' || getenv('GITHUB_REF') !== 'refs/heads/main') {
        return [null, "the event is {$event}, not a push to main or a pull request"];
    }
    // `branch` is the name of the branch that ran, so a pull request from the `main` of a fork is in this list too.
    $commits = run('gh', 'api', 'repos/' . getenv('GITHUB_REPOSITORY') . '/actions/workflows/ci.yml/runs?branch=main&status=success&per_page=50',
        '--jq', '.workflow_runs[] | select(.event == "push" or .event == "workflow_dispatch") | .head_sha');
    if ($commits === null) {
        return [null, 'GitHub did not say which runs succeeded'];
    }
    if (preg_match('/^[0-9a-f]{40,64}$/', $commits[0] ?? '') !== 1) {
        return [null, 'no earlier run on main succeeded'];
    }
    if (run('git', 'merge-base', '--is-ancestor', $commits[0], $head) === null) {
        return [null, "{$commits[0]}, which last succeeded, is not an ancestor"];
    }
    return [$commits[0], 'the last successful run on main'];
}

$head = $argv[2] ?? (getenv('PR_HEAD') ?: (getenv('GITHUB_SHA') ?: 'HEAD'));
[$base, $why] = isset($argv[1]) ? [$argv[1], 'as asked'] : findBase($head);

$paths = [];
if ($base !== null) {
    // Without renames, so that the old name of a file counts too.
    exec('git diff --name-only --no-renames -z ' . escapeshellarg($base) . ' ' . escapeshellarg($head) . ' --', $output, $status);
    $paths = array_values(array_filter(explode("\0", implode("\n", $output)), static fn (string $path) => $path !== ''));
    if ($status !== 0) {
        [$base, $why, $paths] = [null, "git could not compare {$base} with {$head}", []];
    }
}
$jobs = CiRules::select($paths);

echo $base === null ? "Every job runs: {$why}.\n" : "Compared with {$base}, {$why}: " . count($paths) . " files changed.\n";
foreach ($paths as $path) {
    echo '  ', addcslashes($path, "\0..\37"), ': ', implode(' ', CiRules::jobsFor($path)) ?: 'docs tests only', "\n";
}
$left = array_values(array_diff(CiRules::JOBS, $jobs));
echo 'Run: ', implode(' ', $jobs) ?: 'docs tests only', "\n";
echo 'Left out: ', implode(' ', $left) ?: 'nothing', "\n";

$file = (string) getenv('GITHUB_OUTPUT');
if ($file !== '' && !isset($argv[1])) {
    $lines = array_map(static fn (string $job) => "{$job}=" . (in_array($job, $jobs, true) ? 'true' : 'false') . "\n", CiRules::JOBS);
    file_put_contents($file, implode('', $lines), FILE_APPEND);
}
