<?php

namespace App\Names;

final class Shop implements Named
{
    public function name(): string
    {
        return 'shop';
    }

    public static function greet(\App\OldNames\Named $one): string
    {
        return "hello {$one->name()}";
    }
}
