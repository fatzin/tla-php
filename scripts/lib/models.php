<?php

declare(strict_types=1);

/** Seconds in a runtime such as 00:01:30. */
function toSeconds(string $time): int
{
    return array_reduce(explode(':', $time), static fn (int $carry, string $part) => $carry * 60 + (int) $part, 0);
}

/**
 * The models that the manifests of tlaplus/Examples describe.
 *
 * @return list<array{spec: string, config: string, model: array<string, mixed>}> paths from the root of the examples
 */
function readModels(string $root): array
{
    $models = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getFilename() !== 'manifest.json') {
            continue;
        }
        $manifest = json_decode((string) file_get_contents($file->getPathname()), true);
        foreach ($manifest['modules'] ?? [] as $module) {
            foreach ($module['models'] ?? [] as $model) {
                $models[] = ['spec' => $module['path'], 'config' => $model['path'], 'model' => $model];
            }
        }
    }
    usort($models, static fn (array $a, array $b) => $a['config'] <=> $b['config']);
    return $models;
}

/**
 * Runs commands, some at a time.
 *
 * @template K of array-key
 * @param array<K, array{command: list<string>, directory: string}> $commands
 * @param Closure(K, int, string, string): void $onExit receives the key, the exit code (124 when timeout(1) stopped it), and the two outputs
 */
function runCommands(array $commands, int $jobs, Closure $onExit): void
{
    $running = [];
    while ($commands !== [] || $running !== []) {
        while ($commands !== [] && count($running) < $jobs) {
            $key = array_key_first($commands);
            ['command' => $command, 'directory' => $directory] = $commands[$key];
            unset($commands[$key]);
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, ['XDEBUG_MODE' => 'off'] + getenv());
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $running[$key] = ['process' => $process, 'pipes' => $pipes, 'out' => '', 'err' => ''];
        }
        usleep(20000);
        foreach ($running as $key => $run) {
            // Asked before reading, so that nothing written before the end is missed.
            $status = proc_get_status($run['process']);
            $running[$key]['out'] .= stream_get_contents($run['pipes'][1]);
            $running[$key]['err'] .= stream_get_contents($run['pipes'][2]);
            if (!$status['running']) {
                ['out' => $out, 'err' => $err] = $running[$key];
                proc_close($run['process']);
                unset($running[$key]);
                $onExit($key, $status['exitcode'], $out, $err);
            }
        }
    }
}
