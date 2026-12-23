<?php

declare(strict_types=1);

namespace App\Included;

const FACTOR = 2;

if (!\function_exists('App\Included\double')) {
    function double(int $number): int
    {
        return FACTOR * $number;
    }
}
