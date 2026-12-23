<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** A public method, or the constructor, as the module calls it. */
final readonly class Action
{
    /**
     * @param list<string> $parameters their TLA+ names
     * @param list<string> $domains the set each one ranges over
     * @param string $outcome an expression over the parameters and the state before the call:
     *   <<"return" or "throw", the value or the exception's class, line, file, <<properties after>>>>
     * @param bool $changes false for a method that is only there because PHP may warn in it
     */
    public function __construct(
        public MethodInfo $method,
        public array $parameters,
        public array $domains,
        public string $outcome,
        public bool $changes = true,
    ) {
    }
}
