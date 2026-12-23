<?php

declare(strict_types=1);

namespace TlaPhp\Php;

/** What a PHP value is, apart from being null. */
enum Kind
{
    case Int;
    case Bool;
    case String;
    case Enum;
    /** An array with the keys 0..n-1 in order: a sequence in TLA+. */
    case List;
    /** Any other array: a function from its keys in TLA+, which forgets their order. */
    case Map;
    /** The literal `[]`, a list or a map. */
    case EmptyArray;
    /** An array whose keys and values nothing describes. */
    case UnknownArray;
    /** Only null. */
    case Null;
    /** `$this`, for methods that return it. */
    case This;
}
