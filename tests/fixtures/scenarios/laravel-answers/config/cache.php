<?php

return [
    'default' => env('CACHE_STORE', 'redis'),
    'stores' => [
        'array' => ['driver' => 'array', 'serialize' => false],
        'database' => ['driver' => 'database', 'table' => 'cache'],
        'file' => ['driver' => 'file'],
        'redis' => ['driver' => 'redis', 'connection' => 'cache'],
    ],
];
