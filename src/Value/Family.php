<?php

declare(strict_types=1);

namespace TlaPhp\Value;

/** Values TLC can compare with each other. Comparing across families is an error, except with model values. */
enum Family: string
{
    case Int = 'integer';
    case Bool = 'boolean';
    case String = 'string';
    case Model = 'model value';
    case Set = 'set';
    case Function = 'function';
}
