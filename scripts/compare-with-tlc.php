<?php

declare(strict_types=1);

use TlaPhp\Error\TlaError;
use TlaPhp\Syntax\Parser;

/*
 * Runs TLC and `tla check` on the same models and compares the exit code, the
 * states generated, the distinct states and the depth, and the length of the
 * trace when there is an error.
 *
 *   php scripts/compare-with-tlc.php path/to/tla2tools.jar path/to/Examples
 *       [--mutations=0] [--seed=1] [--max-runtime=00:00:05] [--timeout=60]
 *       [--jobs=4] [--filter=substring] [--keep=directory] [--coverage=1]
 *
 * With --mutations=N it does so on N copies of the models with one random
 * change each: a number replaced by a string, /\ by \/, a prime removed. These
 * reach the errors, which the examples rarely do. The same seed makes the same
 * changes. --keep leaves the cases that differ, with both outputs, in a directory.
 *
 * With --coverage=1 it also compares what -coverage says, except costs and how many
 * values a variable took, which TLC estimates.
 *
 * Exits with 1 when a verdict or the counts differ. Two different error codes
 * ("code") are only listed: TLC uses 255 for errors that it did not foresee, and
 * sometimes 75 and sometimes 76 for an invariant that cannot be evaluated. So are
 * models that draw random values ("random"), which each tool draws its own way.
 *
 * It needs Java. TLC runs without the Java parts of the community modules, so
 * it evaluates their definitions.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/coverage.php';
require __DIR__ . '/lib/models.php';

[$paths, $options] = [[], ['mutations' => '0', 'seed' => '1', 'max-runtime' => '00:00:05', 'timeout' => '60', 'jobs' => '4', 'filter' => '', 'keep' => '', 'coverage' => '']];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $argument, $match) !== 1) {
        $paths[] = realpath($argument);
    } elseif (array_key_exists($match[1], $options)) {
        $options[$match[1]] = $match[2];
    } else {
        fwrite(STDERR, "Unknown option --{$match[1]}\n");
        exit(1);
    }
}
if (count($paths) !== 2 || in_array(false, $paths, true)) {
    fwrite(STDERR, "Usage: php scripts/compare-with-tlc.php <tla2tools.jar> <Examples directory> [--mutations=N] [--seed=N] [--max-runtime=HH:MM:SS] [--timeout=S] [--jobs=N] [--filter=S] [--keep=directory] [--coverage=1]\n");
    exit(1);
}
[$jar, $root] = $paths;

/** What to look for, what to put there. */
const MUTATIONS = [
    ['/\b\d+\b/', '"bug"'], ['/\b\d+\b/', '7'], ['/\\\\in\b/', '\\notin'], ['~/\\\\~', '\\/'], ["/(?<=\\w)'/", ''],
    ['/\\\\cup\b/', '\\cap'], ['/\\\\E\b/', '\\A'], ['/\\\\A\b/', '\\E'], ['/ \+ /', ' - '], ['/"\w+"/', '5'],
    ['/\bTRUE\b/', '{}'], ['/\{\}/', '0'], ['/<<>>/', '1'], ['/ = /', ' /= '], ['/\bTHEN\b/', 'THEN 1 = '],
    ['/(?<=\w)\.\w+\b/', '.nofield'], ['/!\.\w+\b/', '!.nofield'],
];

/** The module with one change outside comments, and a description of it; null when the change drawn finds no place. */
function mutate(string $source, Random\Randomizer $random): ?array
{
    [$pattern, $replacement] = MUTATIONS[$random->getInt(0, count(MUTATIONS) - 1)];
    // Comments and what is before the module, blanked so that positions stay the same.
    $blank = static fn (array $match): string => str_repeat(' ', strlen($match[0]));
    $code = preg_replace_callback('/\A.*?MODULE[^\n]*|\(\*.*?\*\)|\\\\\*[^\n]*/s', $blank, $source);
    if (preg_match_all($pattern, $code, $found, PREG_OFFSET_CAPTURE) === 0) {
        return null;
    }
    [$text, $at] = $found[0][$random->getInt(0, count($found[0]) - 1)];
    $line = substr_count($source, "\n", 0, $at) + 1;
    $mutated = substr_replace($source, $replacement, $at, strlen($text));
    // SANY checks proofs too, and TLA-PHP leaves them to `tla prove`: a change there compares nothing.
    try {
        if (Parser::parseModule($mutated) == Parser::parseModule($source)) {
            return null;
        }
    } catch (TlaError) {
        // Both should refuse it.
    }
    return [$mutated, "line {$line}: {$text} -> {$replacement}"];
}

/** @return array{list<string>|null, int} generated, distinct and depth of a complete search; states in the trace */
function readReport(string $output): array
{
    preg_match_all('/([\d,]+) states generated.*?([\d,]+) distinct states found/', $output, $counts, PREG_SET_ORDER);
    preg_match('/depth of the complete state graph search is (\d+)/', $output, $depth);
    $last = end($counts);
    return [$last === false ? null : [$last[1], $last[2], $depth[1] ?? '?'], preg_match_all('/^State \d+: /m', $output)];
}

$maxRuntime = toSeconds($options['max-runtime']);
$models = array_values(array_filter(readModels($root), static fn (array $job) => ($job['model']['mode'] ?? null) === 'exhaustive search'
    && $job['model']['runtime'] !== 'unknown' && toSeconds($job['model']['runtime']) <= $maxRuntime
    && ($options['filter'] === '' || str_contains($job['config'], $options['filter']))));
if ($models === []) {
    fwrite(STDERR, "No models to compare\n");
    exit(1);
}

$work = sys_get_temp_dir() . '/compare-with-tlc-' . getmypid();
mkdir($work);
$remove = static function (string $directory) use (&$remove): void {
    foreach (new FilesystemIterator($directory) as $file) {
        $file->isDir() && !$file->isLink() ? $remove($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($directory);
};
register_shutdown_function(static fn () => $remove($work));

$library = array_merge(glob(__DIR__ . '/../modules/community/*.tla') ?: [], glob(__DIR__ . '/../modules/tlaps/*.tla') ?: []);
$random = new Random\Randomizer(new Random\Engine\Mt19937((int) $options['seed']));
$cases = [];
$total = (int) $options['mutations'] ?: count($models);
while (count($cases) < $total) {
    $job = (int) $options['mutations'] === 0 ? $models[count($cases)] : $models[$random->getInt(0, count($models) - 1)];
    $name = $job['config'];
    $source = (string) file_get_contents("{$root}/{$job['spec']}");
    if ((int) $options['mutations'] > 0) {
        $mutated = mutate($source, $random);
        if ($mutated === null) {
            continue;
        }
        [$source, $change] = $mutated;
        $name .= "  {$change}";
    }
    $directory = $work . '/' . count($cases);
    mkdir($directory);
    foreach ([...$library, ...(glob(dirname("{$root}/{$job['spec']}") . '/*.{tla,cfg}', GLOB_BRACE) ?: [])] as $file) {
        copy($file, $directory . '/' . basename($file));
    }
    file_put_contents($directory . '/' . basename($job['spec']), $source);
    copy("{$root}/{$job['config']}", "{$directory}/Model.cfg");
    $cases[] = ['name' => $name, 'directory' => $directory, 'spec' => basename($job['spec']), 'isRandom' => preg_match('/\bRandom(Element|Subset|ization)/', $source) === 1];
}

$commands = [];
foreach ($cases as $index => ['directory' => $directory, 'spec' => $spec]) {
    $limit = ['timeout', $options['timeout']];
    $coverage = $options['coverage'] === '' ? [] : ['-coverage', '1'];
    $commands["{$index} php"] = ['directory' => $directory, 'command' => [...$limit, PHP_BINARY, '-d', 'memory_limit=2G', __DIR__ . ($coverage === [] ? '/../bin/tla' : '/lib/check-with-all-lines.php'), 'check', $spec, '-config', 'Model.cfg', ...$coverage]];
    $commands["{$index} tlc"] = ['directory' => $directory, 'command' => [
        ...$limit, 'java', '-Xmx1g', '-XX:+UseSerialGC', '-XX:TieredStopAtLevel=1', '-Dtlc2.tool.impl.Tool.cdot=true', '-cp', $jar, 'tlc2.TLC',
        '-noTE', '-workers', '1', '-metadir', "{$directory}/meta", $spec, '-config', 'Model.cfg', ...$coverage,
    ]];
}

$summary = [];
$codes = [];
$pending = [];
runCommands($commands, (int) $options['jobs'], static function (string $key, int $exitCode, string $out, string $err) use ($cases, $options, $remove, &$summary, &$codes, &$pending): void {
    [$index, $tool] = explode(' ', $key);
    $pending[$index][$tool] = [$exitCode, $out . $err];
    if (count($pending[$index]) < 2) {
        return;
    }
    ['php' => [$ours, $ourOutput], 'tlc' => [$theirs, $theirOutput]] = $pending[$index];
    unset($pending[$index]);
    [$ourCounts, $ourTrace] = readReport($ourOutput);
    [$theirCounts, $theirTrace] = readReport($theirOutput);
    $detail = "TLC exit {$theirs}, TLA-PHP exit {$ours}";
    $kind = match (true) {
        in_array(124, [$ours, $theirs], true) || str_contains($ourOutput, 'Allowed memory size') => 'too slow',
        str_contains($ourOutput, 'TLA-PHP does not') || str_contains($ourOutput, 'not supported') => 'unsupported',
        ($ours === 0) !== ($theirs === 0) => 'VERDICT',
        $ours !== $theirs => 'code',
        $ours === 0 && $ourCounts !== $theirCounts => $cases[$index]['isRandom'] ? 'random' : 'COUNTS',
        // A trace that ends in a cycle may take another way around it.
        in_array($ours, [11, 12], true) && $ourTrace !== $theirTrace => 'TRACE',
        $options['coverage'] !== '' && $ours === 0 && !$cases[$index]['isRandom'] && ($difference = compareCoverage($ourOutput, $theirOutput)) !== null => 'COVERAGE',
        default => 'same',
    };
    if ($kind === 'COUNTS' || $kind === 'random') {
        $detail = 'generated/distinct/depth TLC ' . implode('/', $theirCounts ?? ['none']) . ', TLA-PHP ' . implode('/', $ourCounts ?? ['none']);
    } elseif ($kind === 'COVERAGE') {
        $detail = $difference;
    } elseif ($kind === 'TRACE') {
        $detail = "states in the trace: TLC {$theirTrace}, TLA-PHP {$ourTrace}";
    }
    $summary[$kind] = ($summary[$kind] ?? 0) + 1;
    if ($kind === 'same') {
        $codes[$ours] = ($codes[$ours] ?? 0) + 1;
    } else {
        echo str_pad($kind, 13), $cases[$index]['name'], "  ({$detail})\n";
        if ($options['keep'] !== '' && $kind !== 'too slow') {
            @mkdir("{$options['keep']}/{$index}", recursive: true);
            foreach ([$cases[$index]['spec'], 'Model.cfg'] as $file) {
                copy("{$cases[$index]['directory']}/{$file}", "{$options['keep']}/{$index}/{$file}");
            }
            file_put_contents("{$options['keep']}/{$index}/php.txt", $ourOutput);
            file_put_contents("{$options['keep']}/{$index}/tlc.txt", $theirOutput);
        }
    }
    $remove($cases[$index]['directory']);
});

ksort($codes);
echo "\n";
foreach ($summary as $kind => $count) {
    echo str_pad($kind, 13), $count, "\n";
}
echo 'same, by exit code: ', implode(', ', array_map(static fn (int $code, int $count) => "{$code}: {$count}", array_keys($codes), $codes)), "\n";
exit(array_intersect_key($summary, ['VERDICT' => 1, 'COUNTS' => 1, 'TRACE' => 1, 'COVERAGE' => 1]) === [] ? 0 : 1);
