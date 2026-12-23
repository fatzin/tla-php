<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use TlaPhp\Php\Attribute\Invariant;

/** A method that only calls a facade, and changes nothing that the class holds. */
final class FacadeStates
{
    private int $calls = 0;
    private ?\Closure $unused = null;

    public function store(): void
    {
        Cache::store('session');
    }

    #[Invariant]
    public function fine(): bool
    {
        return $this->calls === 0;
    }
}
