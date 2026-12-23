<?php

return [
    'host' => getenv('DB_HOST') ?: 'db',
    'user' => getenv('DB_USER') ?: 'app',
    'password' => getenv('DB_PASSWORD') ?: 'app',
    'name' => getenv('DB_NAME') ?: 'app',
];
