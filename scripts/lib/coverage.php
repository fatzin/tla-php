<?php

declare(strict_types=1);

/**
 * The lines of the last coverage report in the output of TLC or `tla check`.
 *
 * @return list<array{string, string, string, list<string>}> for each predicate: its name, all of its title, its two numbers, and its expressions with their counts
 */
function readCoverage(string $output): array
{
    $start = strrpos($output, 'The coverage statistics at');
    $predicates = [];
    foreach ($start === false ? [] : explode("\n", substr($output, $start)) as $line) {
        if (str_starts_with($line, 'End of statistics')) {
            break;
        }
        if (preg_match('/^<((\S+) .*)>(?:: (\d+:\d+))?$/', $line, $match) === 1) {
            $predicates[] = [$match[2], $match[1], $match[3] ?? '', []];
        } elseif (preg_match('/^  \|*(line \d+, col \d+ to line \d+, col \d+ of module \w+: \d+)/', $line, $match) === 1 && $predicates !== []) {
            $predicates[count($predicates) - 1][3][] = $match[1];
        }
    }
    return $predicates;
}

/**
 * What TLC says that the other report does not; null when there is nothing.
 * The other must have a line for every expression, because TLC shows the parts
 * of an expression when their costs differ, which `tla check` does not have.
 */
function compareCoverage(string $ours, string $theirs): ?string
{
    [$ours, $theirs] = [readCoverage($ours), readCoverage($theirs)];
    if (array_column($ours, 0) !== array_column($theirs, 0)) {
        return 'TLC has ' . implode(', ', array_column($theirs, 0)) . '; TLA-PHP has ' . implode(', ', array_column($ours, 0));
    }
    foreach ($theirs as $index => [, $title, $states, $lines]) {
        if ($states !== $ours[$index][2]) {
            return "<{$title}> TLC {$states}, TLA-PHP {$ours[$index][2]}";
        }
        $missing = array_diff($lines, $ours[$index][3]);
        if ($missing !== []) {
            return "<{$title}> " . count($missing) . ' of ' . count($lines) . ' lines differ, such as ' . reset($missing);
        }
    }
    return null;
}
