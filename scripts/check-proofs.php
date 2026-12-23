<?php

declare(strict_types=1);

/*
 * Runs `tla prove` on every module with proofs under a directory and says how
 * many of their obligations it proves. They come from projects whose authors
 * proved them with TLAPM and its solvers.
 *
 *   php scripts/check-proofs.php path/to/tlaplus-Examples [--timeout=2] [--workers=auto] [--filter=text] [--keep=directory]
 */

$directory = $argv[1] ?? null;
if ($directory === null || !is_dir($directory)) {
    fwrite(STDERR, "Usage: php scripts/check-proofs.php <directory> [--timeout=seconds] [--workers=auto] [--filter=text] [--keep=directory]\n");
    exit(1);
}
$options = ['timeout' => '2', 'filter' => '', 'keep' => '', 'workers' => 'auto'];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--(\w+)=(.*)$/', $argument, $match) === 1 && isset($options[$match[1]])) {
        $options[$match[1]] = $match[2];
    }
}
$paths = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'tla' && str_contains($file->getPathname(), $options['filter'])
        && preg_match('/^\s*(PROOF\b|BY\b|OBVIOUS\b|OMITTED\b|<\d+>)/m', (string) file_get_contents($file->getPathname())) === 1) {
        $paths[] = $file->getPathname();
    }
}
sort($paths);
$totals = [];
foreach ($paths as $path) {
    $command = [PHP_BINARY, __DIR__ . '/../bin/tla', 'prove', $path, '--workers', $options['workers'], '--timeout', $options['timeout'], '--nofp'];
    $output = [];
    exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output, $exitCode);
    $last = end($output) ?: '';
    $name = substr($path, strlen(rtrim($directory, '/')) + 1);
    echo str_pad($name, 70), ' ', $last, "\n";
    if ($options['keep'] !== '') {
        file_put_contents($options['keep'] . '/' . strtr($name, '/', '_') . '.txt', implode("\n", $output) . "\n");
    }
    if (preg_match('/^(\d+) obligations: (.*?)\. Finished/', $last, $match) === 1) {
        foreach (explode(', ', $match[2]) as $part) {
            [$count, $verdict] = explode(' ', $part, 2);
            $totals[$verdict] = ($totals[$verdict] ?? 0) + (int) $count;
        }
    } else {
        $totals['files not understood'] = ($totals['files not understood'] ?? 0) + 1;
    }
}
echo "\n";
foreach ($totals as $verdict => $count) {
    echo str_pad($verdict, 24), $count, "\n";
}
