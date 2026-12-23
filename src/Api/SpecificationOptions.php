<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * The options of `tla check` that say what to check. Those that print more or write files are only on the command line.
 * Use named arguments: new ones may come in any place.
 *
 * @api
 */
final readonly class SpecificationOptions
{
    /**
     * @param string|null $config the configuration, instead of the `.cfg` with the name of the specification
     * @param bool|null $deadlock whether a deadlock is an error; null leaves it to the configuration, where it is one
     * @param int $workers processes that check
     * @param int|null $seed repeats the random choices of a run
     * @param int|null $simulate so many random behaviors instead of every state. That never proves anything, so it never ends with `Verdict::NoErrorFound`
     * @param int $depth how many steps each of these takes
     * @param int|null $maxDepth searches depth first, for behaviors of at most so many states (`-dfid`)
     * @param list<string> $invariants expressions to check besides those of the configuration (`-inv`)
     * @param bool $liveness whether temporal properties are checked (`-lncheck`)
     * @param int|null $maxSetSize the most elements of a set that is enumerated
     * @param string|null $memory the memory that PHP may use during the check, such as 512M. Null leaves the limit of the program as it is
     * @throws InvalidOptions
     */
    public function __construct(
        public ?string $config = null,
        public ?bool $deadlock = null,
        public int $workers = 1,
        public ?int $seed = null,
        public ?int $simulate = null,
        public int $depth = 100,
        public ?int $maxDepth = null,
        public array $invariants = [],
        public bool $liveness = true,
        public ?int $maxSetSize = null,
        public ?string $memory = '4G',
    ) {
        PhpOptions::checkNumbers(['workers' => $workers, 'simulate' => $simulate, 'depth' => $depth], 1);
        PhpOptions::checkNumbers(['maxDepth' => $maxDepth, 'maxSetSize' => $maxSetSize], 0);
        PhpOptions::checkMemory($memory);
        if ($seed !== null && ($seed < -2147483648 || $seed > 2147483647)) {
            throw new InvalidOptions("seed needs a 32-bit integer, not {$seed}.");
        }
        if ($maxDepth !== null && $simulate !== null) {
            throw new InvalidOptions('maxDepth does not work with simulate, which does not look at every state.');
        }
        if ($maxDepth !== null && $workers > 1) {
            throw new InvalidOptions('maxDepth works with one worker only.');
        }
    }
}
