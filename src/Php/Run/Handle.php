<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * Keeps the number PHP gives an object. It is free again, for the next one, when the object is gone.
 * It has no properties: `==` compares those of two objects, and their numbers do not count.
 */
final class Handle
{
    /** @var \WeakMap<self, int>|null the numbers in use, while a program runs that can see them */
    private static ?\WeakMap $numbers = null;
    /** @var array<int, ?\WeakReference<Obj>> whose they are */
    private static array $owners = [];
    private static int $highest = 0;
    /** @var list<int> those of objects that are gone, the next one last */
    private static array $free = [];
    /** @var list<array{int, ?\WeakReference<Obj>, ?int}>|null those of objects in cycles that the host looks at now, which may stay after all, and how much of the interpreter goes with each */
    private static ?array $looked = null;
    /** @var list<array{int, \WeakReference<Obj>}> those of objects that the host found in a cycle by itself, where a destructor may keep them */
    private static array $unsure = [];
    /** @var (\Closure(Obj): ?int)|null */
    private static ?\Closure $measure = null;

    public static function start(): void
    {
        [self::$numbers, self::$owners, self::$highest, self::$free, self::$looked, self::$unsure] = [new \WeakMap(), [], 0, [], null, []];
    }

    public static function stop(): void
    {
        [self::$numbers, self::$owners] = [null, []];
    }

    public static function take(?Obj $owner = null, ?int $number = null): ?self
    {
        if (self::$numbers === null) {
            return null;
        }
        if (self::$unsure !== []) {
            self::settle();
        }
        $handle = new self();
        $number ??= array_pop(self::$free) ?? ++self::$highest;
        self::$numbers[$handle] = $number;
        self::$owners[$number] = $owner === null ? null : \WeakReference::create($owner);
        return $handle;
    }

    public function getNumber(): ?int
    {
        return self::$numbers[$this] ?? null;
    }

    public function __destruct()
    {
        $number = self::$numbers[$this] ?? null;
        if ($number === null) {
            return;
        }
        if (self::$looked !== null) {
            $object = self::$owners[$number]?->get();
            self::$looked[] = [$number, self::$owners[$number], $object === null || self::$measure === null ? null : (self::$measure)($object)];
        } elseif (self::$owners[$number]?->get() !== null) {
            self::$unsure[] = [$number, self::$owners[$number]];
        } else {
            self::$free[] = $number;
            self::$owners[$number] = null;
        }
    }

    /** Gives the numbers back of what is gone, and those of what stayed to their objects. */
    private static function settle(): void
    {
        [$unsure, self::$unsure] = [self::$unsure, []];
        foreach ($unsure as [$number, $weak]) {
            $object = $weak->get();
            if ($object?->getNumber() === $number) {
                $object->renumber($number);
            } else {
                self::$free[] = $number;
                self::$owners[$number] = null;
            }
        }
    }

    /**
     * Has the host free the objects that only refer to each other.
     *
     * @param (\Closure(Obj): ?int)|null $measure how many objects and arrays of the interpreter go with an object, itself included, or null when that is not known
     * @return array{?int, int} how many objects and arrays are gone besides those of the interpreter, or null when it is not known, and how many objects
     */
    public static function collect(?\Closure $measure): array
    {
        self::settle();
        [self::$looked, self::$measure] = [[], $measure];
        $found = gc_collect_cycles();
        [$looked, self::$looked, self::$measure] = [self::$looked, null, null];
        $gone = 0;
        $isSure = true;
        foreach (array_reverse($looked) as [$number, $weak, $size]) {
            $object = $weak?->get();
            if ($object !== null) {
                // A destructor is to run first, or something still refers to it.
                $object->renumber($number);
                $isSure = false;
                continue;
            }
            self::$free[] = $number;
            $gone++;
            $found = $found === null || $size === null ? null : $found - $size + 1;
        }
        return [$isSure ? $found : ($gone === 0 ? 0 : null), $gone];
    }
}
