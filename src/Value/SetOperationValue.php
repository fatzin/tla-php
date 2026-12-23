<?php

declare(strict_types=1);

namespace TlaPhp\Value;

use TlaPhp\Error\TlaEvaluationError;

/**
 * `S \cup T`, `S \cap T` or `S \ T` where a side is infinite, so membership
 * can be tested without enumerating, as in `x \in Nat \ {0}`.
 */
final class SetOperationValue extends SetValue
{
    public function __construct(
        public readonly string $operator,
        public readonly SetValue $left,
        public readonly SetValue $right,
    ) {
    }

    public function contains(Value $value): bool
    {
        return match ($this->operator) {
            '\cup' => $this->left->contains($value) || $this->right->contains($value),
            '\cap' => $this->left->contains($value) && $this->right->contains($value),
            '\\' => $this->left->contains($value) && !$this->right->contains($value),
        };
    }

    public function isFinite(): bool
    {
        return match ($this->operator) {
            '\cup' => $this->left->isFinite() && $this->right->isFinite(),
            '\cap' => $this->left->isFinite() || $this->right->isFinite(),
            '\\' => $this->left->isFinite(),
        };
    }

    protected function enumerate(): array
    {
        $source = $this->left->isFinite() ? $this->left : $this->right;
        $elements = [];
        foreach ($source->getElements() as $element) {
            if ($this->contains($element)) {
                $elements[] = $element;
            }
        }
        if ($this->operator === '\cup') {
            throw new TlaEvaluationError('Internal error: a finite union should be enumerated directly');
        }
        return $elements;
    }

    protected function computeKey(): string
    {
        return $this->isFinite()
            ? parent::computeKey()
            : '~' . $this->operator . $this->left->getKey() . $this->right->getKey();
    }
}
