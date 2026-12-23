<?php

declare(strict_types=1);

namespace TlaPhp\Check;

use TlaPhp\Value\SetValue;

/** What the command line asks of `tla check`, other than what to check. */
final readonly class CheckOptions
{
    /**
     * @param list<string> $invariants expressions to check as invariants too
     * @param list<string> $postconditions names `Module!Operator` to evaluate at the end too
     * @param list<array{string, string}> $traceFiles format (json or tla) and path of files for the trace of an error
     */
    public function __construct(
        /** Minutes between coverage reports; null for none. */
        public ?int $coverage = null,
        /** Go on after a violated invariant or action property. */
        public bool $isContinuing = false,
        /** Print only the variables that changed in the states of a trace. */
        public bool $showsDifferences = false,
        /** Print the VIEW of the states of a trace. */
        public bool $showsView = false,
        /** Surround messages with their numbers, for editors. */
        public bool $isTool = false,
        public bool $hasWarnings = true,
        /** Print lazy sets, such as SUBSET S, as they are written. */
        public bool $isTerse = false,
        /** Search depth first, to at most this many states in a behavior. */
        public ?int $maxDepth = null,
        /** Whether to check temporal properties. */
        public bool $checksLiveness = true,
        public int $maxSetSize = SetValue::MAX_SIZE,
        public array $invariants = [],
        /** Check that every behavior has fewer states than this. */
        public ?int $invariantLevel = null,
        public array $postconditions = [],
        public ?StateDump $dump = null,
        public array $traceFiles = [],
        /** Where to write the specification of the trace of an error, a directory; null for none. */
        public ?string $traceSpecification = null,
        /** A trace in JSON that the search has to follow. */
        public ?string $loadedTrace = null,
        /** Seconds between checkpoints; null for none. */
        public ?float $checkpointInterval = null,
        /** Where checkpoints go. */
        public string $checkpointDirectory = 'states',
        /** The search to go on with. */
        public ?Checkpoint $recovered = null,
        /** After how many seconds to end the search with exit code 2, between two states; null for never. */
        public ?int $maxSeconds = null,
    ) {
    }
}
