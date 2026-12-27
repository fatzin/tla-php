<?php

declare(strict_types=1);

namespace TlaPhp\Php\Attribute;

/**
 * A class that describes an application at work: `setUp()` fills the database,
 * each #[Process] method is a request or command that runs at the same time as
 * the others, and #[Invariant], #[AtEnd] and #[Eventually] methods say what must
 * be true. `tla php` runs the application's own code in every order.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Scenario
{
    /**
     * @param ?string $isolation read committed, repeatable read or serializable; without it, the default of the database
     * @param int $workers how many queue workers run jobs at the same time
     * @param int $crashes how many processes may die half-way, at any step
     * @param int $redeliveries how many times the queue may deliver a job that was already delivered
     * @param list<int> $delays seconds that pass at some moment, one after the other
     * @param ?bool $serial whether every order has to end as if one process came after the other, in whatever order; without it, only
     *     when no method says what must be true, and with a warning otherwise
     * @param ?string $database mysql or postgres; without it, what the configuration of the project says, or else mysql
     * @param int $failures how many calls to other systems (HTTP, mail, a queue) may fail, before or after these did their work
     */
    public function __construct(
        public ?string $isolation = null,
        public int $workers = 1,
        public int $crashes = 0,
        public int $redeliveries = 0,
        public array $delays = [],
        public ?string $database = null,
        public ?bool $serial = null,
        public int $failures = 0,
    ) {
    }
}
