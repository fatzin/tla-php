<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** An exception of the interpreted program on its way to a `catch`. */
final class Thrown extends \Exception
{
    public function __construct(public readonly Obj $object)
    {
        parent::__construct($object->class);
    }
}
