<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * The options of `tla php`, with the same names and meanings. Use named arguments: new ones may come in any place.
 *
 * @api
 */
final readonly class PhpOptions
{
    /**
     * @param string|null $class only this class
     * @param string|null $project the directory of the application, when the scenario is not inside of it
     * @param string|null $database mysql or postgres, instead of what the configuration says
     * @param string|null $isolation read-committed, repeatable-read or serializable
     * @param int|null $crashes processes that may die between two steps
     * @param int|null $redeliveries jobs that may be delivered twice
     * @param bool $serial whether every order has to end as if one process came after the other, also with rules
     * @param int|null $maxStates ends the search after so many states: 200,000 when it is null
     * @param int|null $maxSeconds ends each search after so many seconds
     * @param string|null $memory the memory that PHP may use during the check, such as 512M. Null leaves the limit of the program as it is
     * @param bool $stuck whether an object that no call can change any more is an error; for a class
     * @param int|null $workers processes that check a class
     * @param int|null $failures calls to other systems that may fail, before or after these did their work
     * @throws InvalidOptions
     */
    public function __construct(
        public ?string $class = null,
        public ?string $project = null,
        public ?string $database = null,
        public ?string $isolation = null,
        public ?int $crashes = null,
        public ?int $redeliveries = null,
        public bool $serial = false,
        public ?int $maxStates = null,
        public ?int $maxSeconds = null,
        public ?string $memory = '4G',
        public bool $stuck = false,
        public ?int $workers = null,
        public ?int $failures = null,
    ) {
        if (!in_array($database, [null, 'mysql', 'postgres'], true)) {
            throw new InvalidOptions("There is no database '{$database}': use mysql or postgres.");
        }
        if (!in_array($isolation, [null, 'read-committed', 'repeatable-read', 'serializable'], true)) {
            throw new InvalidOptions("There is no isolation level '{$isolation}': use read-committed, repeatable-read or serializable.");
        }
        self::checkNumbers(['crashes' => $crashes, 'redeliveries' => $redeliveries, 'failures' => $failures, 'maxStates' => $maxStates, 'maxSeconds' => $maxSeconds], 0);
        self::checkNumbers(['workers' => $workers], 1);
        self::checkMemory($memory);
    }

    /**
     * @internal
     * @param array<string, int|null> $numbers
     */
    public static function checkNumbers(array $numbers, int $least): void
    {
        foreach ($numbers as $name => $number) {
            if ($number !== null && $number < $least) {
                throw new InvalidOptions("{$name} needs a number from {$least} on, not {$number}.");
            }
        }
    }

    /** @internal */
    public static function checkMemory(?string $memory): void
    {
        if ($memory !== null && preg_match('/^[1-9]\d*[KMG]?$/i', $memory) !== 1) {
            throw new InvalidOptions("memory needs a size such as 4G, not '{$memory}'.");
        }
    }
}
