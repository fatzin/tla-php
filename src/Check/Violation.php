<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Value\Value;

/**
 * Stops the search: an invariant or property is violated, a deadlock is
 * reached, or evaluation failed. The trace leads to the state with fingerprint
 * `$at`, then optionally to one more state that was not recorded.
 */
final class Violation extends \Exception
{
    /**
     * @param list<string> $messages printed with `Error: ` in front
     * @param array{0: array<string, Value>, 1: string, 2?: Action}|null $last a final state, its action's label and the action
     */
    public function __construct(
        public readonly int $exitCode,
        public readonly array $messages,
        public readonly ?string $at,
        public readonly ?array $last = null,
    ) {
        parent::__construct(implode("\n", $messages));
    }
}
