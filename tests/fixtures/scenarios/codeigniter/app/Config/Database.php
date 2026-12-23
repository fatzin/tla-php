<?php

namespace Config;

use CodeIgniter\Database\Config;

class Database extends Config
{
    public string $defaultGroup = 'default';

    /** @var array<string, mixed> */
    public array $default = [
        'hostname' => 'localhost',
        'database' => 'tickets',
        'charset' => 'utf8mb4',
        'DBCollat' => 'utf8mb4_general_ci',
        'DBDriver' => 'MySQLi',
        'DBDebug' => true,
    ];
}
