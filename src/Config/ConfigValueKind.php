<?php

declare(strict_types=1);

namespace TlaPhp\Config;

enum ConfigValueKind: string
{
    case Int = 'int';
    case String = 'string';
    case Bool = 'bool';
    case Model = 'model';
    case Set = 'set';
    case Tuple = 'tuple';
}
