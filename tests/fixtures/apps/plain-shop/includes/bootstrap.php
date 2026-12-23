<?php

define('BASE_PATH', dirname(__DIR__));
require_once BASE_PATH . '/includes/functions.php';
$config = require BASE_PATH . '/includes/config.php';

spl_autoload_register(function (string $class): void {
    $file = BASE_PATH . '/includes/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

set_exception_handler(function (Throwable $error): void {
    http_response_code(500);
    echo 'Something went wrong: ' . $error->getMessage();
});

$db = new mysqli($config['host'], $config['user'], $config['password'], $config['name']);
$db->set_charset('utf8mb4');
session_name('shop');
session_start();
