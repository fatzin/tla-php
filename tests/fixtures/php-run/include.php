<?php

namespace Including;

function main(): void
{
    $name = 'x';
    $config = require __DIR__ . '/included/config.inc';
    echo json_encode([$config['name'], $config['double'](4), $added]), "\n";
    echo json_encode([require_once __DIR__ . '/included/helpers.inc', require_once __DIR__ . '/included/helpers.inc']), "\n";
    echo \Including\Helpers\greet('Ana'), "\n";
}
