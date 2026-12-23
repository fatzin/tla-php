<?php
namespace Scratch;

use Symfony\Component\EventDispatcher\EventDispatcher;
use TlaPhp\Php\Attribute\{Invariant, Values, Range, Constraint};

final class Listener
{
    public function __construct(public int $id) {}
    public function __invoke(object $event, string $name, EventDispatcher $d): void
    {
        $event->log[] = $this->id;
    }
}

final class Ev
{
    public array $log = [];
}

/** EventDispatcher with three listeners to add and remove at three priorities; a ghost list records what should happen. */
final class DispatcherCheck extends EventDispatcher
{
    /** @var list<Listener> */
    private array $l = [];
    /** @var list<array{int, int, int}> priority, sequence, listener id: the registrations that should exist */
    private array $ghost = [];
    private int $seq = 0;
    private array $lastFired = [];
    private array $lastExpected = [];
    private int $dispatches = 0;

    public function __construct()
    {
        parent::__construct();
        $this->l = [new Listener(0), new Listener(1), new Listener(2)];
    }

    public function register(#[Range(0, 2)] int $who, #[Range(-1, 1)] int $priority): void
    {
        $this->seq++;
        $this->ghost[] = [$priority, $this->seq, $who];
        parent::addListener('e', $this->l[$who], $priority);
    }

    public function unregister(#[Range(0, 2)] int $who): void
    {
        $this->ghost = array_values(array_filter($this->ghost, fn ($g) => $g[2] !== $who));
        parent::removeListener('e', $this->l[$who]);
    }

    public function fire(): void
    {
        $this->dispatches++;
        $event = new Ev();
        $this->dispatch($event, 'e');
        $this->lastFired = $event->log;
        $g = $this->ghost;
        usort($g, fn ($a, $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);
        $this->lastExpected = array_map(fn ($x) => $x[2], $g);
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->seq <= 4 && $this->dispatches <= 2;
    }

    #[Invariant]
    public function dispatchedInPriorityOrder(): bool
    {
        return $this->lastFired === $this->lastExpected;
    }

    #[Invariant]
    public function hasListenersAgrees(): bool
    {
        return $this->hasListeners('e') === ($this->ghost !== []);
    }

    #[Invariant]
    public function getListenersAgrees(): bool
    {
        return count($this->getListeners('e')) === count($this->ghost);
    }
}
