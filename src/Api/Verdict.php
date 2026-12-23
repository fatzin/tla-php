<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * How a check ended. Only `NoErrorFound` is a success: a new case may come, so ask isSuccess()
 * or compare with that one, and never list those that are failures.
 *
 * @api
 */
enum Verdict: string
{
    /** Every state was looked at, at least one rule was checked, and the report warns of nothing. */
    case NoErrorFound = 'no-error-found';
    /** Nothing was found, and the report says that something was not really checked: `Result::$warnings`. The command line ends with 0 here. */
    case Warned = 'warned';
    /** A rule is false: exit codes 12 and 13, and 10 for an ASSUME or a POSTCONDITION. */
    case Violated = 'violated';
    /** Processes that wait for ever, an object that no call can change any more, or a deadlock: 11. */
    case Stuck = 'stuck';
    /** The code fails by itself, with an `Error` or a warning of PHP, or an `Assert` of a specification: 14. */
    case Failed = 'failed';
    /** A limit ended the search, and nothing was found before: 2, and any search that never looks at every state. */
    case Incomplete = 'incomplete';
    /** It could not be checked: what is not modelled, code that does not parse, a specification that cannot be evaluated. All the other codes. */
    case NotChecked = 'not-checked';

    public function isSuccess(): bool
    {
        return $this === self::NoErrorFound;
    }

    /**
     * @internal
     * @param list<string> $warnings
     */
    public static function of(int $exitCode, array $warnings): self
    {
        return match ($exitCode) {
            0 => $warnings === [] ? self::NoErrorFound : self::Warned,
            2 => self::Incomplete,
            11 => self::Stuck,
            10, 12, 13 => self::Violated,
            14 => self::Failed,
            default => self::NotChecked,
        };
    }
}
