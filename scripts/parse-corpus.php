<?php

declare(strict_types=1);

/*
 * Parses every .tla (and .cfg) file under a directory and reports what fails.
 *
 *   php scripts/parse-corpus.php path/to/tlaplus-Examples [--show=20] [--proofs]
 *
 * --proofs also reads the proofs, as `tla prove` does.
 */

use TlaPhp\Config\ConfigParser;
use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Syntax\Parser;

require __DIR__ . '/../vendor/autoload.php';

$directory = $argv[1] ?? null;
if ($directory === null || !is_dir($directory)) {
    fwrite(STDERR, "Usage: php scripts/parse-corpus.php <directory> [--show=N]\n");
    exit(1);
}
$show = 20;
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--show=')) {
        $show = (int) substr($argument, 7);
    }
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
$counts = ['tla ok' => 0, 'tla unsupported' => 0, 'tla error' => 0, 'cfg ok' => 0, 'cfg error' => 0];
$errors = [];
$unsupported = [];
$started = microtime(true);
foreach ($files as $file) {
    $path = $file->getPathname();
    $extension = $file->getExtension();
    if ($extension !== 'tla' && $extension !== 'cfg') {
        continue;
    }
    $source = file_get_contents($path);
    try {
        if ($extension === 'tla') {
            Parser::parseModule($source, $path, in_array('--proofs', $argv, true));
        } else {
            ConfigParser::parse($source, $path);
        }
        $counts["{$extension} ok"]++;
    } catch (TlaUnsupportedError $error) {
        $counts['tla unsupported']++;
        $reason = preg_replace('/^.*?:\d+:\d+: /', '', $error->getMessage());
        $unsupported[$reason] = ($unsupported[$reason] ?? 0) + 1;
    } catch (TlaSyntaxError | TlaConfigError $error) {
        $counts["{$extension} error"]++;
        $errors[] = $error->getMessage();
    }
}

foreach ($counts as $name => $count) {
    echo str_pad($name, 18), $count, "\n";
}
printf("time              %.2fs\n", microtime(true) - $started);
if ($unsupported !== []) {
    echo "\nUnsupported:\n";
    arsort($unsupported);
    foreach ($unsupported as $reason => $count) {
        echo "  {$count}  {$reason}\n";
    }
}
if ($errors !== []) {
    echo "\nErrors (first {$show}):\n";
    foreach (array_slice($errors, 0, $show) as $message) {
        echo "  {$message}\n";
    }
}
exit($counts['tla error'] + $counts['cfg error'] === 0 ? 0 : 1);
