<?php

declare(strict_types=1);

// Runs the tests of PHP itself (the .phpt files of php-src) on the interpreter of
// `tla php`, and says how many get the output that PHP gives.
//
//     php scripts/check-phpt.php path/to/php-src [--filter=^Zend/tests] [--shard=1/4] [--jobs=4] [--timeout=20]
//         [--show=all|wrong|refused|stopped|passed] [--output] [--json=file] [--real=file] [--strict]
//
// Without --filter it takes the language and the extensions that every PHP 8.5 has. --filter= alone takes all of php-src.
// The real PHP never runs the code of a test, only our interpreter does, each time
// in a process of its own, which can write no files but in a directory made for it, and reach no network.
// --filter is a regular expression for the name of a test. --shard takes each fourth test, to run the parts side by side. --json saves all results. --real reads what `run-tests.php -W file` of php-src wrote, and says how many of the tests that the real PHP passes here pass with us too. --output also prints what each test shown answered. --strict exits with 1 when an answer is wrong.

use TlaPhp\Php\Run\Disk;
use TlaPhp\Php\Run\Lint;
use TlaPhp\Php\Run\Settings;
use TlaPhp\Scripts\Phpt;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/phpt.php';

if (($argv[1] ?? '') === '--one') {
    // This is one of the processes that were started below.
    ob_start();
    array_map(stream_wrapper_unregister(...), array_intersect(['http', 'https', 'ftp', 'ftps'], stream_get_wrappers()));
    $needs = json_decode((string) file_get_contents($argv[2]), true);
    // The process that started this one has PHP compile a text: this one can start nothing.
    [$questions, $answers] = [fopen('php://fd/3', 'w'), fopen('php://fd/4', 'r')];
    $compile = static function (string $source) use ($questions, $answers): array {
        fwrite($questions, base64_encode($source) . "\n");
        return (array) unserialize((string) base64_decode((string) fgets($answers), true), ['allowed_classes' => false]);
    };
    $phpt = new Phpt($argv[3], $compile, $argv[4], $argv[5]);
    $tell = static function (array $result): void {
        ob_end_clean();
        $result[2] = substr($result[2], 0, 50_000);
        echo "\n", base64_encode(serialize($result));
    };
    register_shutdown_function(static function () use ($phpt, $tell): void {
        $result = $phpt->judgeKilled();
        $result === null || $tell($result);
    });
    $tell($phpt->judge($needs));
    exit(0);
}

$usage = "Usage: php scripts/check-phpt.php path/to/php-src [--filter=pattern] [--shard=1/4] [--jobs=N] [--timeout=seconds] [--show=all|wrong|refused|stopped|passed] [--output] [--json=file] [--real=file] [--strict]\n";
$directory = null;
$filter = '^(Zend/tests|tests/(basic|classes|func|lang|output|run-test|security|strings)|ext/(bcmath|ctype|date|hash|json|mbstring|pcre|random|reflection|spl|standard|uri)/tests)/';
[$jobs, $timeout, $show, $json, $real, $showsOutput, $isStrict, $shard, $shards] = [4, 20.0, null, null, null, false, false, 0, 1];
foreach (array_slice($argv, 1) as $argument) {
    match (true) {
        str_starts_with($argument, '--filter=') => $filter = substr($argument, 9),
        str_starts_with($argument, '--jobs=') => $jobs = max(1, (int) substr($argument, 7)),
        str_starts_with($argument, '--timeout=') => $timeout = (float) substr($argument, 10),
        str_starts_with($argument, '--show=') => $show = substr($argument, 7),
        str_starts_with($argument, '--json=') => $json = substr($argument, 7),
        str_starts_with($argument, '--real=') => $real = substr($argument, 7),
        preg_match('~^--shard=(\d+)/(\d+)$~', $argument, $match) === 1 => [$shard, $shards] = [(int) $match[1] % (int) $match[2], (int) $match[2]],
        $argument === '--output' => $showsOutput = true,
        $argument === '--strict' => $isStrict = true,
        default => $directory = realpath($argument),
    };
}
if ($real !== null && !is_file($real)) {
    fwrite(STDERR, "There is no {$real}\n");
    exit(64);
}
if (!is_string($directory) || !is_file("{$directory}/ext/standard/basic_functions.stub.php")) {
    fwrite(STDERR, $usage);
    exit(64);
}

$tests = [];
foreach (['Zend/tests', 'tests', 'ext', 'sapi'] as $part) {
    foreach (is_dir("{$directory}/{$part}") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$directory}/{$part}", FilesystemIterator::SKIP_DOTS)) : [] as $file) {
        $name = substr($file->getPathname(), strlen($directory) + 1);
        if ($file->getExtension() === 'phpt' && preg_match($filter === '' ? '//' : '~' . str_replace('~', '\~', $filter) . '~', $name) === 1) {
            $tests[] = $name;
        }
    }
}
sort($tests);
$tests = array_values(array_filter($tests, static fn (int $index) => $index % $shards === $shard, ARRAY_FILTER_USE_KEY));
$needs = Phpt::readNeeds($directory);
$needsFile = (string) tempnam(sys_get_temp_dir(), 'phpt');
file_put_contents($needsFile, json_encode($needs));
$command = [PHP_BINARY];
foreach (Phpt::getSafeSettings($needs) as $setting) {
    array_push($command, '-d', $setting);
}
// Each test writes in a directory of its own, and only there.
$home = sys_get_temp_dir() . '/tla-' . getmypid();
mkdir($home, 0o700);
$number = 0;

/** @var array<string, array{string, string, string}> $results verdict, reason and output of each test */
$results = [];
$running = [];
$waiting = $tests;
while ($waiting !== [] || $running !== []) {
    while ($waiting !== [] && count($running) < $jobs) {
        $test = array_shift($waiting);
        $own = [];
        $settings = (new Phpt("{$directory}/{$test}"))->getSettings();
        foreach (Settings::selectForHost($settings) as $name => $value) {
            array_push($own, '-d', "{$name}={$value}");
        }
        $output = tmpfile();
        mkdir($place = "{$home}/" . ++$number, 0o700);
        $own = [...$own, '-d', 'open_basedir=' . implode(PATH_SEPARATOR, [dirname(__DIR__), $directory, $needsFile, '/dev/null', '/dev/zero', '/dev/full', '/dev/urandom', '/dev/random', $place])];
        $process = proc_open([...$command, ...$own, '-d', 'display_startup_errors=0', '-d', 'memory_limit=512M', '-d', 'max_execution_time=' . (int) ceil($timeout), __FILE__, '--one', $needsFile, "{$directory}/{$test}", $place, $directory], [['file', '/dev/null', 'r'], $output, $output, ['pipe', 'w'], ['pipe', 'r']], $pipes, $place, ['XDEBUG_MODE' => 'off']);
        stream_set_blocking($pipes[3], false);
        $running[$test] = [$process, $output, microtime(true), $pipes, '', $settings, $place];
    }
    foreach ($running as $test => [$process, $output, $start, $pipes, $question, $settings, $place]) {
        $question .= stream_get_contents($pipes[3]);
        if (str_ends_with($question, "\n")) {
            fwrite($pipes[4], base64_encode(serialize(Lint::check((string) base64_decode(rtrim($question), true), Settings::selectForCompiler($settings)))) . "\n");
            $question = '';
        }
        $running[$test][4] = $question;
        $status = proc_get_status($process);
        // PHP itself ends a test that computes for longer than the limit. A busy machine, or sleep(), may take three times as long.
        $isLate = microtime(true) - $start > 3 * $timeout + 1;
        if ($status['running'] && !$isLate) {
            continue;
        }
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        rewind($output);
        $text = (string) stream_get_contents($output);
        fclose($output);
        array_map(fclose(...), $pipes);
        proc_close($process);
        unset($running[$test]);
        Disk::remove($place); // one that was stopped could not do it
        // What PHP says of the settings before it runs anything is no part of the result.
        $text = (string) preg_replace('/^(PHP [\w ]+:  PHP Startup: .*|\s*)\n/m', '', $text);
        // It is the last line: PHP says itself that a function needed too much memory.
        $result = @unserialize((string) base64_decode(substr((string) strrchr("\n{$text}", "\n"), 1), true), ['allowed_classes' => false]);
        $results[$test] = is_array($result) ? [$result[0], $result[1], substr($result[2], 0, 50_000)] : ['refused', match (true) {
            $isLate || str_contains($text, 'Maximum execution time') => 'it did not end in time',
            str_contains($text, 'Allowed memory size') => 'it needs more memory than it may use',
            default => 'a defect of the interpreter: ' . (trim($text) === '' ? "the process ended with {$status['exitcode']}" : strtok(trim($text), "\n")),
        }, ''];
    }
    usleep(2000);
}
unlink($needsFile);
rmdir($home);
ksort($results);
if ($json !== null) {
    file_put_contents($json, json_encode($results, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
}

// The tests that the real PHP passes, by their names.
$known = [];
foreach ($real === null ? [] : (file($real, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
    if (preg_match('~^PASSED\t.*?((?:Zend/tests|tests|ext/\w+/tests|sapi/\w+/tests)/\S+\.phpt)~', $line, $match) === 1) {
        $known[$match[1]] = true;
    }
}
$tables = [];
$reasons = [];
foreach ($results as $test => [$verdict, $reason, $output]) {
    preg_match('~^(Zend/tests|tests/[\w-]+|\w+/\w+/tests|[^/]+)~', $test, $match);
    foreach ([$match[1] ?? $test, 'all'] as $group) {
        $tables[$group][$verdict] = ($tables[$group][$verdict] ?? 0) + 1;
        if (isset($known[$test])) {
            $tables[$group]['real'] = ($tables[$group]['real'] ?? 0) + 1;
            $tables[$group]['both'] = ($tables[$group]['both'] ?? 0) + (int) ($verdict === 'passed');
        }
    }
    if ($verdict === 'not applicable') {
        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
    }
    if ($show !== null && ($show === $verdict || $show === 'all')) {
        echo "{$verdict}  {$test}", $reason === '' ? '' : '  ' . str_replace("\n", ' ', $reason), "\n";
        if ($showsOutput) {
            echo preg_replace('/^/m', '    | ', $output), "\n";
        }
    }
}
$all = $tables['all'] ?? [];
unset($tables['all']);
ksort($tables);
$columns = ['tests', 'passed', 'wrong', 'refused', 'stopped', 'not appl', 'of all', ...($known === [] ? [] : ['PHP does', 'of those', 'share'])];
$print = static function (string $group, array $cells): void {
    echo str_pad($group, 24), implode('', array_map(static fn (int|string $cell) => str_pad((string) $cell, 9, ' ', STR_PAD_LEFT), $cells)), "\n";
};
$print('', $columns);
$share = static fn (int $part, int $of) => $of === 0 ? '-' : sprintf('%.1f %%', 100 * $part / $of);
foreach ($tables + ['all' => $all] as $group => $counts) {
    $count = static fn (string $verdict) => $counts[$verdict] ?? 0;
    $total = array_sum($counts) - $count('real') - $count('both');
    $print($group, [
        $total, $count('passed'), $count('wrong'), $count('refused'), $count('stopped'), $count('not applicable'), $share($count('passed'), $total),
        ...($known === [] ? [] : [$count('real'), $count('both'), $share($count('both'), $count('real'))]),
    ]);
}
echo "\nNot applicable, for the test needs or expects:\n";
arsort($reasons);
foreach ($reasons as $reason => $count) {
    printf("%6d  %s\n", $count, $reason);
}
exit($isStrict && ($all['wrong'] ?? 0) > 0 ? 1 : 0);
