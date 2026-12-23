<?php
namespace Scratch;

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use TlaPhp\Php\Attribute\{Invariant, Values, Ignore, Constraint};

/** AttributeBag (default mode) against a ghost array. */
final class AttrCheck extends AttributeBag
{
    private array $ghost = [];

    public function set(#[Values('a', 'b')] string $name, #[Values(1, 2)] mixed $value): void
    {
        parent::set($name, $value);
        $this->ghost[$name] = $value;
    }

    public function remove(#[Values('a', 'b')] string $name): mixed
    {
        $r = parent::remove($name);
        if ($r !== ($this->ghost[$name] ?? null)) {
            $this->ghost['__bad'] = 1;
        }
        unset($this->ghost[$name]);
        return $r;
    }

    public function get(#[Values('a', 'b')] string $name, #[Values(null, 9)] mixed $default = null): mixed
    {
        return parent::get($name, $default);
    }

    #[Ignore('takes the session array by reference')]
    public function initialize(array &$attributes): void
    {
        parent::initialize($attributes);
    }

    public function replace(#[Values([], ['a' => 1])] array $attributes): void
    {
        parent::replace($attributes);
        $this->ghost = $attributes;
    }

    public function clear(): mixed
    {
        $r = parent::clear();
        if ($r !== $this->ghost) {
            $this->ghost['__bad'] = 1;
        }
        $this->ghost = [];
        return $r;
    }

    public function setName(#[Values('attributes')] string $name): void
    {
        parent::setName($name);
    }

    #[Constraint]
    public function small(): bool
    {
        return count($this->ghost) <= 2;
    }

    #[Invariant]
    public function allAgreesWithTheGhost(): bool
    {
        return $this->all() === $this->ghost && $this->count() === count($this->ghost);
    }

    #[Invariant]
    public function hasAndGetAgree(): bool
    {
        foreach (['a', 'b'] as $n) {
            if ($this->has($n) !== array_key_exists($n, $this->ghost)) {
                return false;
            }
            if ($this->has($n) && $this->get($n) !== $this->ghost[$n]) {
                return false;
            }
        }
        return true;
    }
}
