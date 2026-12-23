<?php

declare(strict_types=1);

/*
 * Loads every module that has a .cfg next to it, binds the constants and
 * evaluates its ASSUMEs, as TLC does before checking. Reports what fails.
 *
 *   php scripts/assume-corpus.php path/to/tlaplus-Examples [--show=30] [--toolbox] [--verbose]
 *
 * Toolbox-generated models (*.toolbox/) are skipped unless --toolbox is given:
 * some evaluate large constant expressions.
 */

use TlaPhp\Error\TlaError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Eval\Model;

require __DIR__ . '/../vendor/autoload.php';

$directory = $argv[1] ?? null;
if ($directory === null || !is_dir($directory)) {
    fwrite(STDERR, "Usage: php scripts/assume-corpus.php <directory> [--show=N]\n");
    exit(1);
}
$show = 30;
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--show=')) {
        $show = (int) substr($argument, 7);
    }
}

$counts = ['ok' => 0, 'unsupported' => 0, 'missing module' => 0, 'error' => 0];
$missing = [];
$errors = [];
$unsupported = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'cfg') {
        continue;
    }
    if (str_contains($file->getPathname(), '.toolbox/') && !in_array('--toolbox', $argv, true)) {
        continue;
    }
    $tla = preg_replace('/\.cfg$/', '.tla', $file->getPathname());
    if (!is_file($tla)) {
        continue;
    }
    if (in_array('--verbose', $argv, true)) {
        fwrite(STDERR, $tla . "\n");
    }
    try {
        Model::load($tla, $file->getPathname())->checkAssumptions();
        $counts['ok']++;
    } catch (TlaUnsupportedError $error) {
        $counts['unsupported']++;
        $reason = preg_replace('/^.*?:\d+:\d+: /', '', $error->getMessage());
        $unsupported[$reason] = ($unsupported[$reason] ?? 0) + 1;
    } catch (TlaError $error) {
        if (preg_match('/Cannot find module (\w+)/', $error->getMessage(), $match) === 1) {
            $counts['missing module']++;
            $missing[$match[1]] = ($missing[$match[1]] ?? 0) + 1;
            continue;
        }
        $counts['error']++;
        $errors[] = basename($tla) . ': ' . $error::class . ': ' . str_replace("\n", ' ', $error->getMessage());
    }
}
foreach ($counts as $name => $count) {
    echo str_pad($name, 12), $count, "\n";
}
if ($unsupported !== []) {
    echo "\nUnsupported:\n";
    arsort($unsupported);
    foreach ($unsupported as $reason => $count) {
        echo "  {$count}  {$reason}\n";
    }
}
if ($missing !== []) {
    arsort($missing);
    echo "\nMissing modules (community modules are not built in yet):\n  ";
    echo implode(', ', array_map(fn ($name, $count) => "{$name} ({$count})", array_keys($missing), $missing)), "\n";
}
if ($errors !== []) {
    echo "\nErrors (first {$show}):\n";
    foreach (array_slice($errors, 0, $show) as $message) {
        echo "  {$message}\n";
    }
}
exit($counts['error'] === 0 ? 0 : 1);
