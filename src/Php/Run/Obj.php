<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * An object of the interpreted program. The host's own handles and arrays give
 * it PHP's identity, aliasing and `==`.
 */
class Obj
{
    /** What fills in an object that was made without reading it, as an ORM's proxies are. */
    public ?Lambda $lazy = null;
    /** What the program itself made it with, newLazyGhost() or newLazyProxy(): "ghost" or "proxy". */
    public ?string $laziness = null;
    /** What the program gave to fill it in with. */
    public mixed $initializer = null;
    /** The object that a lazy proxy stands for, after somebody asked for it. */
    public ?Obj $instance = null;
    /** Whether what is no property of it is an element: an ArrayObject with ARRAY_AS_PROPS. */
    public bool $isBag = false;
    /** @var array<int|string, true>|null the order of its properties, where it is not that of the class */
    public ?array $order = null;
    /** How many loops go over its properties now. */
    public int $rounds = 0;
    /** Whether serialize() leaves it as it is, instead of filling it in. */
    public bool $staysLazy = false;
    /** @var array<string, true> its properties that are not lazy any more, although they may have no value */
    public array $settled = [];
    /** Why it could not be built, for a service that others only have at hand: an error for who uses it. */
    public ?string $missing = null;
    /** @var array<string, true> declared properties that were unset: `__get` and `__set` answer for these */
    public array $gone = [];

    /** What a closure calls `$this`. It is here to go before the number does. */
    public ?Obj $object = null;

    /** The object of the host that does the work of this one, where PHP's own class is not written again here. */
    public ?object $host = null;

    /** @param array<string, mixed> $props the initialized properties */
    public function __construct(public string $class, public array $props = [])
    {
        $this->handle = Handle::take($this);
    }

    /** Declared last, for the host lets go of properties in their order. */
    private ?Handle $handle;

    /** Gives a clone a number of its own. Copies of a whole state, which are many, have none. */
    public function renumber(?int $number = null): void
    {
        $this->handle = Handle::take($this, $number);
    }

    /** For what PHP has no object for, such as the function that an array names. */
    public function dropNumber(): void
    {
        $this->handle = null;
    }

    /** The number PHP would give it, or null where no program can see it. */
    public function getNumber(): ?int
    {
        return $this->handle?->getNumber();
    }
}
