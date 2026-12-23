<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Support\Defer\{DeferredCallback, DeferredCallbackCollection};
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Values};

/**
 * The real DeferredCallbackCollection. Documented (docs of defer()): a callback registered with a name replaces
 * an earlier one of the same name, so a name runs once; invoke() runs what is registered, once, and empties the collection;
 * forget($name) cancels the callbacks of that name. $registered is the model: names in the order of their last registration.
 */
final class DeferCheck extends DeferredCallbackCollection
{
    /** @var list<string> names run, in order, as 'name#serial' */
    private array $log = [];
    /** @var list<string> */
    private array $registered = [];
    private int $serial = 0;
    private bool $wrong = false;

    public function register(#[Values('x', 'y')] string $name): void
    {
        $serial = ++$this->serial;
        $this->offsetSet(null, new DeferredCallback(function () use ($name, $serial) {
            $this->log[] = "{$name}#{$serial}";
        }, $name));
        $this->registered = array_values(array_filter($this->registered, fn ($entry) => !str_starts_with($entry, "{$name}#")));
        $this->registered[] = "{$name}#{$serial}";
    }

    public function invoke(): void
    {
        $before = count($this->log);
        $expected = $this->registered;
        $this->registered = [];
        parent::invoke();
        if (array_slice($this->log, $before) !== $expected) {
            $this->wrong = true;
        }
    }

    public function forget(#[Values('x', 'y')] string $name): void
    {
        $this->registered = array_values(array_filter($this->registered, fn ($entry) => !str_starts_with($entry, "{$name}#")));
        parent::forget($name);
    }

    #[Ignore('driven through register()')] public function offsetSet(mixed $offset, mixed $value): void { parent::offsetSet($offset, $value); }
    #[Ignore('not used here')] public function invokeWhen(?\Closure $when = null): void { parent::invokeWhen($when); }
    #[Ignore('read only')] public function first() { return parent::first(); }
    #[Ignore('not used here')] public function offsetUnset(mixed $offset): void { parent::offsetUnset($offset); }
    #[Ignore('read only')] public function offsetExists(mixed $offset): bool { return parent::offsetExists($offset); }
    #[Ignore('read only')] public function offsetGet(mixed $offset): mixed { return parent::offsetGet($offset); }

    #[Constraint]
    public function small(): bool
    {
        return $this->serial <= 4 && count($this->log) <= 4;
    }

    #[Invariant]
    public function invokeRunsTheLastOfEachNameInOrder(): bool
    {
        return !$this->wrong;
    }

    #[Invariant]
    public function theNamesRegisteredAreTheNamesPending(): bool
    {
        $names = [];
        foreach ($this->callbacks as $callback) {
            $names[$callback->name] = true;
        }
        return count($names) === count($this->registered);
    }
}
