<?php

declare(strict_types=1);

namespace TlaPhp\Api;

/**
 * The outcome of one call of `Tla`: a result for each scenario, or one for a class or a specification.
 *
 * @api
 */
final readonly class Report implements \JsonSerializable
{
    /** That of the first result that is not a success. */
    public Verdict $verdict;
    /** What the command line ends with: the first code that is not 0. */
    public int $exitCode;
    /** What the command line prints for people. */
    public string $text;

    /**
     * @internal
     * @param list<Result> $results
     */
    public function __construct(
        /** @var non-empty-list<Result> */
        public array $results,
        private bool $isOfScenarios,
    ) {
        if ($results === []) {
            throw new \LogicException('Without a result nothing was checked');
        }
        // A code that is not 0 is worse than a warning, wherever it comes.
        $first = $this->getFirst(static fn (Result $result) => $result->exitCode !== 0) ?? $this->getFailure() ?? $results[0];
        $this->verdict = $first->verdict;
        $this->exitCode = $first->exitCode;
        $this->text = implode("\n", array_map(static fn (Result $result) => $result->text, $results));
    }

    public function isSuccess(): bool
    {
        return $this->verdict->isSuccess();
    }

    /** The first result that is not a success, or null when all are. */
    public function getFailure(): ?Result
    {
        return $this->getFirst(static fn (Result $result) => !$result->verdict->isSuccess());
    }

    /** @param \Closure(Result): bool $matches */
    private function getFirst(\Closure $matches): ?Result
    {
        foreach ($this->results as $result) {
            if ($matches($result)) {
                return $result;
            }
        }
        return null;
    }

    /** @return array<string, mixed> the data of `--json` */
    public function toArray(): array
    {
        return $this->isOfScenarios
            ? ['exitCode' => $this->exitCode, 'scenarios' => array_map(static fn (Result $result) => $result->toArray(), $this->results)]
            : $this->results[0]->toArray();
    }

    /** What `--json` prints. */
    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
