<?php

declare(strict_types=1);

/**
 * Times `tla check` on a fixed set of tlaplus/Examples models and checks that
 * their counts still match TLC's.
 *
 *   php scripts/bench.php path/to/Examples [--jobs=4] [--workers=1] [--filter=substring] [-- php options...]
 *
 * Options after `--` go to the PHP that runs bin/tla, as in `-- -d opcache.jit=off`.
 */

const MODELS = [
    'CachingMemory' => 'SpecifyingSystems/CachingMemory/MCWriteThroughCache',
    'LeastCircularSubstring' => 'LeastCircularSubstring/MCLeastCircularSubstringSmall',
    'StaleShrink' => 'StaleViewShrink/StaleShrink',
    'ReadersWriters' => 'ReadersWriters/MC',
    'nbacg_guer01' => 'nbacg_guer01/nbacg_guer01',
    'Disruptor_MPMC' => 'Disruptor/MCDisruptor_MPMC',
    'Chameneos' => 'Chameneos/Chameneos',
    'TokenRing' => 'ewd426/TokenRing',
    'ACP' => 'acp/ACP_SB_TLC',
    'Disruptor_SPMC' => 'Disruptor/MCDisruptor_SPMC',
];

$root = $argv[1] ?? null;
if ($root === null || !is_dir("{$root}/specifications")) {
    fwrite(STDERR, "Usage: php scripts/bench.php <Examples directory> [--jobs=N] [--workers=N] [--filter=S] [-- php options...]\n");
    exit(1);
}
$jobs = 4;
$workers = '1';
$filter = '';
$phpOptions = [];
$arguments = array_slice($argv, 2);
while ($arguments !== []) {
    $argument = array_shift($arguments);
    if ($argument === '--') {
        $phpOptions = $arguments;
        break;
    }
    if (preg_match('/^--jobs=(\d+)$/', $argument, $match) === 1) {
        $jobs = (int) $match[1];
    } elseif (preg_match('/^--workers=(\d+|auto)$/', $argument, $match) === 1) {
        $workers = $match[1];
    } elseif (preg_match('/^--filter=(.*)$/', $argument, $match) === 1) {
        $filter = $match[1];
    }
}

$bin = __DIR__ . '/../bin/tla';
$queue = [];
foreach (MODELS as $name => $path) {
    if ($filter !== '' && !str_contains($name, $filter)) {
        continue;
    }
    $config = "{$root}/specifications/{$path}.cfg";
    $directory = dirname($config);
    $expected = null;
    $manifest = json_decode((string) file_get_contents("{$root}/specifications/" . explode('/', $path)[0] . '/manifest.json'), true);
    foreach ($manifest['modules'] ?? [] as $module) {
        foreach ($module['models'] as $model) {
            if (str_ends_with($model['path'], $path . '.cfg')) {
                $expected = [$model['distinctStates'], $model['totalStates']];
                $spec = "{$root}/" . $module['path'];
            }
        }
    }
    $queue[] = ['name' => $name, 'spec' => $spec ?? "{$directory}/" . basename($path) . '.tla', 'config' => $config, 'expected' => $expected];
}

$running = [];
$results = [];
$total = microtime(true);
while ($queue !== [] || $running !== []) {
    while ($queue !== [] && count($running) < $jobs) {
        $job = array_shift($queue);
        $command = [PHP_BINARY, ...$phpOptions, $bin, 'check', $job['spec'], '-config', $job['config'], '-workers', $workers];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[] = ['process' => $process, 'pipes' => $pipes, 'job' => $job, 'out' => '', 'start' => microtime(true)];
    }
    usleep(10000);
    foreach ($running as $index => &$run) {
        $run['out'] .= stream_get_contents($run['pipes'][1]) . stream_get_contents($run['pipes'][2]);
        $status = proc_get_status($run['process']);
        if ($status['running']) {
            continue;
        }
        $run['out'] .= stream_get_contents($run['pipes'][1]) . stream_get_contents($run['pipes'][2]);
        proc_close($run['process']);
        $seconds = microtime(true) - $run['start'];
        preg_match('/^(\d+) states generated, (\d+) distinct states found/m', $run['out'], $counts);
        $ours = $counts === [] ? null : [(int) $counts[2], (int) $counts[1]];
        $verdict = $ours === null ? 'FAILED: ' . trim(substr($run['out'], -300)) : ($ours === $run['job']['expected'] ? 'ok' : 'COUNTS DIFFER: TLC ' . implode('/', $run['job']['expected']) . ', TLA-PHP ' . implode('/', $ours));
        $results[$run['job']['name']] = sprintf('%-24s %8.2fs  %8s states/s  %s', $run['job']['name'], $seconds, $ours === null ? '-' : number_format($ours[1] / max($seconds, 0.001), 0, '.', ''), $verdict);
        unset($running[$index]);
    }
    unset($run);
    $running = array_values($running);
}
foreach (MODELS as $name => $_path) {
    if (isset($results[$name])) {
        echo $results[$name], "\n";
    }
}
printf("%-24s %8.2fs\n", 'total (wall)', microtime(true) - $total);
