<?php
declare(strict_types=1);

use TlaPhp\Php\Attribute\{Constraint, Invariant};

/** array_push with a spread argument, on a property, on an element of a property, on a local. */
final class ArrayPushSpread
{
    /** @var list<int> */
    private array $plainList = [];
    /** @var list<list<int>> */
    private array $nested = [[]];
    /** @var list<int> */
    private array $viaLocal = [];
    private ?\Closure $unused = null;

    public function onProperty(): void
    {
        $more = [1];
        array_push($this->plainList, ...$more);
    }

    public function onElement(): void
    {
        $more = [2];
        array_push($this->nested[0], ...$more);
    }

    public function onLocal(): void
    {
        $local = $this->viaLocal;
        $more = [3];
        array_push($local, ...$more);
        $this->viaLocal = $local;
    }

    #[Constraint]
    public function small(): bool
    {
        return count($this->plainList) < 1 && count($this->nested[0]) < 1 && count($this->viaLocal) < 1;
    }

    #[Invariant] public function propertyStaysEmpty(): bool { return $this->plainList === []; }
    #[Invariant] public function elementStaysEmpty(): bool { return $this->nested[0] === []; }
    #[Invariant] public function localStaysEmpty(): bool { return $this->viaLocal === []; }
}
