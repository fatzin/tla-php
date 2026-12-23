<?php

declare(strict_types=1);

namespace TlaPhp\Check;

/**
 * What a check prints. With -tool each message goes between two lines with its
 * number and its kind, the ones of TLC, which editors read.
 */
final readonly class Messages
{
    public const int GENERAL = 1000;
    public const int NO_INITIAL_STATE = 2118;
    public const int BEHAVIOR = 2121;
    public const int BACK_TO_STATE = 2122;
    public const int TEMPORAL_VIOLATED = 2116;
    public const int STARTING = 2185;
    public const int FINISHED = 2186;
    public const int MODE = 2187;
    public const int MODE_SIMULATION = 2188;
    public const int COMPUTING_INITIAL = 2189;
    public const int INITIAL_COMPUTED = 2190;
    public const int INITIAL_COMPUTED_REPEATED = 2191;
    public const int CHECKING_TEMPORAL = 2192;
    public const int SUCCESS = 2193;
    public const int DEPTH = 2194;
    public const int CHECKPOINT_STARTED = 2195;
    public const int CHECKPOINT_WRITTEN = 2196;
    public const int RECOVERING = 2197;
    public const int RECOVERED = 2198;
    public const int STATISTICS = 2199;
    public const int PROGRESS = 2200;
    public const int COVERAGE_STARTED = 2201;
    public const int COVERAGE_ENDED = 2202;
    public const int STATISTICS_DEPTH_FIRST = 2204;
    public const int PROGRESS_DEPTH_FIRST = 2205;
    public const int INITIAL_COMPUTED_DEPTH_FIRST = 2207;
    public const int STATISTICS_SIMULATION = 2210;
    public const int STATE = 2217;
    public const int STUTTERING = 2218;
    public const int PARSED = 2219;
    public const int PARSING = 2220;
    public const int COVERAGE_VALUE = 2221;
    public const int VERSION = 2262;
    public const int COUNTER_EXAMPLE = 2264;
    public const int POSTCONDITION_FALSE = 2404;
    public const int POSTCONDITION_FAILED = 2405;
    public const int COVERAGE_NEXT = 2772;
    public const int COVERAGE_INIT = 2773;
    public const int COVERAGE_PROPERTY = 2774;
    public const int COVERAGE_CONSTRAINT = 2778;
    public const int COVERAGE_VARIABLE = 2779;
    public const int PARSING_FAILED = 3002;

    private const int INFO = 0;
    private const int ERROR = 1;
    private const int WARNING = 3;
    private const int STATE_KIND = 4;

    /** @param \Closure(string): void $output receives each message */
    public function __construct(private \Closure $output, public bool $isTool = false, private bool $hasWarnings = true)
    {
    }

    public function info(int $code, string $text): void
    {
        $this->print($code, self::INFO, $text, $text);
    }

    public function error(int $code, string $text): void
    {
        $this->print($code, self::ERROR, $text, "Error: {$text}");
    }

    public function warning(int $code, string $text): void
    {
        if ($this->hasWarnings) {
            $this->print($code, self::WARNING, $text, "Warning: {$text}");
        }
    }

    /** A state of a trace, by its number from 1. */
    public function state(int $number, string $text, int $code = self::STATE): void
    {
        if ($this->isTool) {
            $this->print($code, self::STATE_KIND, "{$number}: {$text}", '');
            return;
        }
        // The name of the step and the variables apart: Php\CheckerOutput reads them so.
        foreach (explode("\n", "State {$number}: {$text}", 2) as $part) {
            ($this->output)($part);
        }
    }

    public function backTo(int $number, string $label): void
    {
        $this->print(self::BACK_TO_STATE, self::STATE_KIND, "{$number}: Back to state: {$label}", "Back to state {$number}: {$label}");
    }

    /** The number of the message that ends a check with an exit code. */
    public static function codeOf(int $exitCode, string $message): int
    {
        $isInitial = str_contains($message, ' is violated by the initial state');
        return match (true) {
            str_starts_with($message, 'State is not completely specified by the initial') => 2106,
            str_starts_with($message, 'State is not completely specified') => 2109,
            str_starts_with($message, 'Evaluating invariant ') => 2111,
            str_starts_with($message, 'Evaluating action property ') => 2113,
            $exitCode === 10 => 2104,
            $exitCode === 11 => 2114,
            $exitCode === 12 => $isInitial ? 2107 : 2110,
            $exitCode === 13 => $isInitial ? 2108 : 2112,
            $exitCode === 14 => 2132,
            $exitCode === 150 => self::PARSING_FAILED,
            default => self::GENERAL,
        };
    }

    private function print(int $code, int $kind, string $toolText, string $text): void
    {
        ($this->output)($this->isTool ? "@!@!@STARTMSG {$code}:{$kind} @!@!@\n{$toolText}\n@!@!@ENDMSG {$code} @!@!@" : $text);
    }
}
