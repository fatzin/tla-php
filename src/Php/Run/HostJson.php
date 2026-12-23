<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * An object of the program inside of what the host's json_encode() writes. The host asks what is
 * in it when it gets there, so that calls, depth and recursion are as in PHP.
 */
final class HostJson implements \JsonSerializable
{
    /** @param \Closure(Obj): mixed $show */
    public function __construct(private readonly Obj $object, private readonly \Closure $show)
    {
    }

    public function jsonSerialize(): mixed
    {
        return ($this->show)($this->object);
    }
}
