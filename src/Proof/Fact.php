<?php

declare(strict_types=1);

namespace TlaPhp\Proof;

/** Something a proof may use. */
final readonly class Fact
{
    /**
     * @param Term|null $formula null for a schema that no formula can say
     * @param bool $isValid whether it holds in every state of the behavior, and not only in the current one
     * @param Schema|null $schema for `ASSUME NEW P(_), ... PROVE ...`, which holds for every operator P
     */
    public function __construct(public ?Term $formula, public bool $isValid, public ?Schema $schema = null)
    {
    }

    /** What it lets a temporal proof use. */
    public function getTemporal(): ?Term
    {
        return $this->formula === null || (!$this->isValid && $this->formula->level > 0) || $this->formula->op === 'always'
            ? $this->formula
            : Term::make('always', [$this->formula]);
    }
}
