<?php
namespace Scratch;

use Symfony\Component\Workflow\Marking;
use TlaPhp\Php\Attribute\{Invariant, Range, Values, Constraint, Ignore};

final class MarkingNumericCheck extends Marking
{
    /** tokens that should be there, from the documentation: mark adds, unmark takes away */
    private int $ghostTotal = 0;
    private array $ghost = [];

    public function mark(#[Values('a', '1')] string $place, #[Range(-1, 2)] int $nbToken = 1): void
    {
        parent::mark($place, $nbToken);
        $this->ghost[$place] = ($this->ghost[$place] ?? 0) + $nbToken;
    }

    public function unmark(#[Values('a', '1')] string $place, #[Range(-1, 2)] int $nbToken = 1): void
    {
        parent::unmark($place, $nbToken);
        $this->ghost[$place] -= $nbToken;
        if ($this->ghost[$place] === 0) {
            unset($this->ghost[$place]);
        }
    }

    #[Ignore('the context is not about tokens')]
    public function setContext(array $context): void
    {
        parent::setContext($context);
    }

    #[Constraint]
    public function bounded(): bool
    {
        return array_sum($this->getPlaces()) <= 4;
    }

    #[Invariant]
    public function everyMarkedPlaceHasTokens(): bool
    {
        foreach ($this->getPlaces() as $count) {
            if ($count < 1) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function hasMeansTokens(): bool
    {
        foreach (['a', '1'] as $p) {
            if ($this->has($p) !== ($this->getTokenCount($p) > 0)) {
                return false;
            }
        }
        return true;
    }

    #[Invariant]
    public function tokensAreConserved(): bool
    {
        return $this->getPlaces() === $this->ghost;
    }
}
