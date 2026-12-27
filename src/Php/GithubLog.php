<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/**
 * What `tla php --github` writes besides the report: the commands that make GitHub
 * Actions show a problem beside the line it is about, and the summary of the job.
 */
final class GithubLog
{
    /** GitHub cuts longer messages itself, in the middle of a line. */
    private const int LONGEST = 3000;

    /** @var array<string, true> the reports told so far */
    private array $told = [];

    /**
     * @param string $workspace the directory of the repository, whose files can be annotated
     * @param string $summary the file of the summary, empty for none
     */
    public function __construct(private readonly string $workspace, private readonly string $summary)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self((string) (getenv('GITHUB_WORKSPACE') ?: getcwd()), (string) getenv('GITHUB_STEP_SUMMARY'));
    }

    /**
     * @param string $name what was checked
     * @param array<string, mixed> $report its data, as for `--json`
     * @param string $text the same for people
     * @return string lines for the output
     */
    public function tell(string $name, array $report, string $text): string
    {
        $exitCode = is_int($report['exitCode'] ?? null) ? $report['exitCode'] : 255;
        $problems = is_array($report['problem'] ?? null) ? [$report['problem']] : (is_array($report['errors'] ?? null) ? $report['errors'] : []);
        $text = trim($text);
        $lines = '';
        foreach ($exitCode === 0 ? [] : $problems as $problem) {
            $message = is_array($problem) && is_string($problem['message'] ?? null) ? $problem['message'] : 'Failed';
            // The whole story, when there is only one.
            $body = count($problems) === 1 && $text !== '' ? $text : $message;
            $lines .= $this->annotate('error', is_array($problem) ? $problem : [], "{$name}: {$message}", $body);
        }
        if ($exitCode === 0 && ($report['neverFinished'] ?? []) !== []) {
            $lines .= $this->annotate('warning', ['file' => $report['file'] ?? null, 'line' => 1], "{$name}: some calls threw every time", $text);
        } elseif ($exitCode === 0 && ($report['alwaysRefused'] ?? []) !== []) {
            $lines .= $this->annotate('warning', ['file' => $report['file'] ?? null, 'line' => 1], "{$name}: some requests were refused every time", $text);
        } elseif ($exitCode === 0 && ($report['nothingChanged'] ?? false) === true) {
            $lines .= $this->annotate('warning', ['file' => $report['file'] ?? null, 'line' => 1], "{$name}: nothing changed in any call", $text);
        }
        if ($this->summary !== '' && !isset($this->told[$name])) {
            $this->told[$name] = true;
            $fence = str_contains($text, '```') ? '````' : '```';
            $details = "<details><summary>" . ($exitCode === 0 ? '✅ ' : '❌ ') . htmlspecialchars($name) . "</summary>\n\n{$fence}text\n{$text}\n{$fence}\n\n</details>\n\n";
            file_put_contents($this->summary, $exitCode === 0 ? $details : str_replace('<details>', '<details open>', $details), FILE_APPEND | LOCK_EX);
        }
        return $lines;
    }

    /** @param array<mixed> $place */
    private function annotate(string $level, array $place, string $title, string $body): string
    {
        $properties = [];
        $file = is_string($place['file'] ?? null) ? $this->locate($place['file']) : null;
        if ($file !== null) {
            $properties[] = 'file=' . self::escape($file, true);
            $properties[] = 'line=' . (is_int($place['line'] ?? null) ? max(1, $place['line']) : 1);
        }
        $properties[] = 'title=' . self::escape(strtok($title, "\n") ?: $title, true);
        $body = strlen($body) > self::LONGEST ? mb_strcut($body, 0, self::LONGEST) . "\n..." : $body;
        return "::{$level} " . implode(',', $properties) . '::' . self::escape($body, false) . "\n";
    }

    /** A file as GitHub names it, or null when it is not one of the repository. */
    private function locate(string $file): ?string
    {
        $path = realpath($file);
        $root = realpath($this->workspace);
        return $path !== false && $root !== false && str_starts_with($path, "{$root}/") ? substr($path, strlen($root) + 1) : null;
    }

    private static function escape(string $text, bool $isProperty): string
    {
        $text = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $text);
        return $isProperty ? str_replace([':', ','], ['%3A', '%2C'], $text) : $text;
    }
}
