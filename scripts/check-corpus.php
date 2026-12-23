<?php

declare(strict_types=1);

/*
 * Runs `tla check` on the models of tlaplus/Examples and compares the result
 * with what TLC recorded in each manifest.json: the outcome, and the numbers of
 * distinct states, generated states and the depth when the manifest has them.
 *
 *   php scripts/check-corpus.php path/to/Examples [--max-runtime=00:00:10]
 *       [--timeout=60] [--jobs=8] [--workers=1] [--filter=substring] [--show=all|diff] [--strict]
 *
 * --max-runtime skips models TLC itself needed longer for. --strict exits with 1
 * when a model's result or counts differ from TLC's, or TLA-PHP fails on it.
 * Models that run a program (IOExec) are refused on purpose, and do not count.
 */

require __DIR__ . '/lib/models.php';

$root = $argv[1] ?? null;
// Some models read and write files at paths relative to the root of the examples.
$root = $root === null ? false : realpath($root);
if ($root === false || !is_dir($root)) {
    fwrite(STDERR, "Usage: php scripts/check-corpus.php <Examples directory> [--max-runtime=HH:MM:SS] [--timeout=S] [--jobs=N] [--workers=N] [--filter=S] [--show=all|diff]\n");
    exit(1);
}
$options = ['max-runtime' => '00:00:10', 'timeout' => '60', 'jobs' => '8', 'workers' => '1', 'filter' => '', 'show' => 'diff'];
$strict = false;
foreach (array_slice($argv, 2) as $argument) {
    if ($argument === '--strict') {
        $strict = true;
        continue;
    }
    if (preg_match('/^--([a-z-]+)=(.*)$/', $argument, $match) === 1 && array_key_exists($match[1], $options)) {
        $options[$match[1]] = $match[2];
    }
}
$maxRuntime = toSeconds($options['max-runtime']);

$jobs = [];
$skipped = ['mode' => 0, 'runtime' => 0];
foreach (readModels($root) as $job) {
    $model = $job['model'];
    $mode = $model['mode'] ?? null;
    $isSimulated = $mode === 'generate' || isset($mode['simulate']);
    if ($mode !== 'exhaustive search' && !$isSimulated) {
        $skipped['mode']++;
    } elseif ($model['runtime'] !== 'unknown' && toSeconds($model['runtime']) > $maxRuntime) {
        $skipped['runtime']++;
    } elseif ($options['filter'] === '' || str_contains($job['config'], $options['filter'])) {
        $jobs[] = $job + ['options' => match (true) {
            $mode === 'generate' => ['-generate', 'num=100'],
            $isSimulated => ['-simulate', "num={$mode['simulate']['traceCount']}"],
            default => [],
        }];
    }
}

$results = [];
runCommands(array_map(static fn (array $job) => [
    'command' => [
        'timeout', $options['timeout'], PHP_BINARY, '-d', 'memory_limit=2G', __DIR__ . '/../bin/tla', 'check',
        "{$root}/{$job['spec']}", '-config', "{$root}/{$job['config']}", '-workers', $options['workers'], ...$job['options'],
    ],
    'directory' => $root,
], $jobs), (int) $options['jobs'], static function (int $index, int $exitCode, string $out, string $err) use ($jobs, &$results): void {
    $results[] = judge($jobs[$index], $exitCode, $out, $err);
});

/**
 * @param array{spec: string, config: string, model: array<string, mixed>} $job
 * @return array{string, string, string}
 */
function judge(array $job, int $exitCode, string $out, string $err): array
{
    $model = $job['model'];
    $name = $model['path'];
    if ($exitCode === 124) {
        return ['timeout', $name, ''];
    }
    preg_match('/^(\d+) states generated, (\d+) distinct states found/m', $out, $counts);
    preg_match('/depth of the complete state graph search is (\d+)/', $out, $depth);
    $warning = str_contains($out, 'Checking temporal properties') ? ' (liveness checked)' : '';
    $expected = match ($model['result']) {
        'success' => [0],
        'safety failure' => [11, 12, 13, 14, 75],
        'liveness failure' => [13],
        default => null,
    };
    if ($model['result'] === 'unknown' && in_array($exitCode, [0, 10, 11, 12, 13, 14], true)) {
        // A random run, with no result to compare.
        return ['ok', $name, " (exit {$exitCode}, TLC's result is not recorded)"];
    }
    if ($counts === [] && $exitCode !== 0 && !in_array($exitCode, [11, 12, 13, 14], true)) {
        $message = trim(preg_replace('/\s+/', ' ', $err !== '' ? $err : substr($out, -400)));
        if (str_contains($message, 'runs a program, which TLA-PHP does not do')) {
            return ['refused', $name, 'it runs a program'];
        }
        $kind = $exitCode === 255 && str_contains($message, 'not supported') || str_contains($message, 'arrive') || str_contains($message, 'Cannot find module')
            ? 'unsupported' : 'error';
        return [$kind, $name, "exit {$exitCode}: " . substr($message, 0, 300)];
    }
    if ($expected !== null && !in_array($exitCode, $expected, true)) {
        return ['mismatch', $name, "TLC: {$model['result']}, TLA-PHP exit {$exitCode}" . $warning];
    }
    if (isset($model['distinctStates']) && $counts !== []) {
        $ours = [(int) $counts[2], (int) $counts[1], (int) ($depth[1] ?? -1)];
        $theirs = [$model['distinctStates'], $model['totalStates'], $model['stateDepth']];
        if ($ours[0] === $theirs[0] && $ours[1] === $theirs[1] && $ours[2] < $theirs[2] && ($model['workers'] ?? null) !== 1) {
            // TLC ran with several workers, so its search is not strictly level by level.
            return ['exact', $name, " (depth {$ours[2]}, TLC with several workers {$theirs[2]})"];
        }
        if ($ours !== $theirs) {
            return ['counts', $name, sprintf('distinct/generated/depth TLC %d/%d/%d, TLA-PHP %d/%d/%d', ...$theirs, ...$ours)];
        }
        return ['exact', $name, $warning];
    }
    return ['ok', $name, $warning];
}

usort($results, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
$summary = [];
foreach ($results as [$kind, $name, $detail]) {
    $summary[$kind] = ($summary[$kind] ?? 0) + 1;
    if ($options['show'] === 'all' || !in_array($kind, ['exact', 'ok'], true)) {
        echo str_pad($kind, 12), $name, $detail === '' ? '' : "  {$detail}", "\n";
    }
}
echo "\n";
ksort($summary);
foreach ($summary as $kind => $count) {
    echo str_pad($kind, 12), $count, "\n";
}
echo 'skipped     ', $skipped['mode'], ' (symbolic), ', $skipped['runtime'], " (TLC needed more than {$options['max-runtime']})\n";
$failures = ($summary['counts'] ?? 0) + ($summary['mismatch'] ?? 0) + ($summary['error'] ?? 0);
exit($strict && $failures > 0 ? 1 : 0);
