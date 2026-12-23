<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run\World;

/** What a scenario checks ended with an exception, which says nothing about whether it is true. */
final class PropertyThrew extends \Exception
{
    /**
     * @param array{string, int} $place
     * @param int $state where it was asked
     */
    public function __construct(string $message, public readonly array $place, public readonly int $state)
    {
        parent::__construct($message);
    }
}
