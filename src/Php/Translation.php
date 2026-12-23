<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** A class as a TLA+ module and its configuration, with the way back from TLA+ names to PHP. */
final readonly class Translation
{
    /**
     * @param array<string, PropertyInfo> $properties by variable, in the order of the module
     * @param array<string, Action> $actions by operator
     * @param array<string, Check> $checks invariants and temporal properties, by operator
     * @param list<string> $skipped public methods that are not in the model, and why
     * @param list<string> $notes
     */
    public function __construct(
        public ClassInfo $class,
        public string $moduleName,
        public string $module,
        public string $config,
        public array $properties,
        public array $actions,
        public array $checks,
        public ?Action $constructor,
        public array $skipped,
        public array $notes,
        /** Whether states outside a #[Constraint] were left out of the search. */
        public bool $isBounded,
        /** The properties of a new object, as a TLA+ tuple; null when there is a constructor. */
        public ?string $firstState = null,
        /** @var list<string> the operators of the constraints */
        public array $constraints = [],
        /** @var list<string> methods that throw whatever happens, and change nothing */
        public array $neverFinished = [],
    ) {
    }
}
