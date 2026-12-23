<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node\Expr;

/** What gc_collect_cycles() does: the host finds the cycles, for the objects of the program are objects of the host. */
final class Collector
{
    /** Whether nobody looks at how many it finds. */
    public bool $isCountUnused = false;
    /** How often it found something, and how much. */
    public int $runs = 0;
    public int $collected = 0;

    /** How many the host counts for one object that has properties. */
    private ?int $size = null;

    public function __construct(private readonly Interpreter $interpreter)
    {
    }

    public function collect(): int
    {
        [$isUnused, $this->isCountUnused] = [$this->isCountUnused, false];
        $kept = $this->interpreter->orphans->exchangeArray([]);
        foreach ($kept as $object) {
            if (!$object->isDestroyed) {
                $object->isDestroyed = true;
                $this->interpreter->bury($object);
            }
        }
        unset($kept, $object);
        $total = $this->find($isUnused);
        $thrown = null;
        // PHP looks again after destructors ran, once. What is left of an object is freed after that.
        for ($round = 0; $round < 2 && $this->interpreter->hasDying(); $round++) {
            $thrown = $this->destroy($thrown);
            $found = $this->find($isUnused);
            $total = $total === null || $found === null ? null : $total + $found;
        }
        foreach ($this->interpreter->fibers->lost as $lost) {
            Interpreter::chain($lost->object, $thrown?->object);
            $thrown = $lost;
        }
        $this->interpreter->fibers->lost = [];
        if ($thrown !== null) {
            throw $thrown;
        }
        $this->runs += (int) ($total !== 0);
        $this->collected += (int) $total;
        return $total ?? ($isUnused ? 0 : throw $this->interpreter->unsupported('How much gc_collect_cycles() finds is not modelled for these objects'));
    }

    /** Finds out how the host counts, which depends on its version. That is to be done before there is anything to find. */
    public function prepare(): void
    {
        if ($this->size !== null) {
            return;
        }
        Handle::collect(null);
        $object = new Obj('stdClass');
        $object->props['self'] = $object;
        unset($object);
        $this->size = 0;
        $this->size = (int) Handle::collect($this->measure(...))[0] - 1;
    }

    /** @param bool $isUnused whether nobody asks how much it is, for to count takes time and memory */
    private function find(bool $isUnused): ?int
    {
        $this->prepare();
        $this->interpreter->collects = true;
        try {
            return Handle::collect($isUnused ? null : $this->measure(...))[0];
        } finally {
            $this->interpreter->collects = false;
        }
    }

    /** How many objects and arrays of the host one object of the program is, or null when it is not known. */
    private function measure(Obj $object): ?int
    {
        if ($object instanceof Lambda) {
            return 1 + (int) ($object->bound !== []) + (int) ($object->native !== null || $object->function->node instanceof Expr);
        }
        if ($object::class !== Obj::class && $object::class !== MortalObj::class) {
            return null;
        }
        $class = $this->interpreter->classOf($object);
        for ($of = $class; $of !== null && !$of->isStub; $of = $of->parent) {
        }
        if ($of !== null && !in_array($of->name, ['stdClass', 'ArrayObject', 'ArrayIterator', 'RecursiveArrayIterator', 'WeakReference'], true) && !$of->isA('Throwable')) {
            return null;
        }
        return $this->size - 1 + (int) ($object->props !== [] && $this->isChanged($object, $class)) + (int) ($object->gone !== []) + (int) ($object->settled !== []) - (int) (($object->props['trace'] ?? null) === [] && $class->isA('Throwable'));
    }

    /** Whether an object has an array of its own for its properties: until one is written, all share that of the class. */
    private function isChanged(Obj $object, ClassDef $class): bool
    {
        $isPlain = static function (mixed $value) use (&$isPlain): bool {
            foreach (is_array($value) ? $value : [] as $key => $part) {
                if (is_object($part) || \ReflectionReference::fromArrayElement($value, $key) !== null || !$isPlain($part)) {
                    return false;
                }
            }
            return true;
        };
        return !$isPlain($object->props) || $object->props !== $this->interpreter->getDefaults($class);
    }

    /** Runs the destructors that are due, as PHP does in a fiber: one that suspends leaves the others to the next fiber. */
    private function destroy(?Thrown $thrown): ?Thrown
    {
        $interpreter = $this->interpreter;
        if ($interpreter->fibers->active === null) {
            // The others wait until one has ended: what it throws may not keep them from running.
            for ($due = $interpreter->takeAllDying(); ($object = array_shift($due)) !== null;) {
                $thrown = $interpreter->end($object, $thrown);
            }
            return $thrown;
        }
        // What dies while one of them runs is destroyed there, and does not wait for the others.
        $due = $interpreter->takeAllDying();
        $turn = 0;
        while ($due !== []) {
            $mine = ++$turn;
            $interpreter->fibers->run('gc_destructor_fiber', static function () use ($interpreter, &$thrown, &$due, &$turn, $mine): void {
                while (($object = array_shift($due)) !== null) {
                    $before = $thrown;
                    $after = $interpreter->end($object, $before);
                    unset($object);
                    if ($turn !== $mine) {
                        // It was suspended, and others went on meanwhile.
                        if ($after !== null && $after !== $before) {
                            throw $after;
                        }
                        return;
                    }
                    $thrown = $after;
                }
            });
        }
        $turn = 0;
        return $thrown;
    }
}
