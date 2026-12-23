<?php

declare(strict_types=1);

namespace TlaPhp\Eval;

use TlaPhp\Value\FunctionLike;
use TlaPhp\Value\SetValue;
use TlaPhp\Value\Value;
use TlaPhp\Value\Values;

/**
 * A function computed on demand, as TLC does for `f[n \in Nat] == ...` and for
 * `[x \in S |-> e]` over an infinite S. Results are memoized.
 */
final class LazyFunctionValue extends FunctionLike
{
    /** @var array<string, Value> */
    private array $memo = [];

    /** @param \Closure(Value): Value $compute */
    public function __construct(private readonly SetValue $domain, private readonly \Closure $compute)
    {
    }

    public function apply(Value $arg): ?Value
    {
        $key = $arg->getKey();
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        if (!$this->domain->contains($arg)) {
            return null;
        }
        return $this->memo[$key] = ($this->compute)($arg);
    }

    public function getDomain(): SetValue
    {
        return $this->domain;
    }

    public function getPairs(): array
    {
        $domain = $this->domain->getElements();
        $values = array_map(fn (Value $element) => $this->apply($element) ?? throw new \LogicException('domain element missing'), $domain);
        return [$domain, $values];
    }

    /** The same function in its canonical, enumerated form. */
    public function toCanonical(): FunctionLike
    {
        [$domain, $values] = $this->getPairs();
        return Values::makeFunction($domain, $values);
    }

    protected function computeKey(): string
    {
        return $this->domain->isFinite() ? $this->toCanonical()->getKey() : '~fn' . spl_object_id($this);
    }
}
