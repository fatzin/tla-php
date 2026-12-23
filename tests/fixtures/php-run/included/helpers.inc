<?php

namespace Including\Helpers;

const HELLO = 'Hello';

function greet(string $name): string
{
    return HELLO . " {$name}";
}
