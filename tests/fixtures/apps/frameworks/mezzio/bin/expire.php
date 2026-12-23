<?php

// Cancels the open orders before a day: php bin/expire.php <day> [--dry-run]
declare(strict_types=1);

use App\Shop\OrderGateway;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

$container = require 'config/container.php';
$day = DateTimeImmutable::createFromFormat('!Y-m-d', $argv[1] ?? '');
if ($day === false) {
    file_put_contents('php://stderr', "Which day?\n");
    exit(1);
}
$orders = $container->get(OrderGateway::class);
foreach ($orders->findOpen($day) as $id) {
    $order = $orders->find($id);
    if (!in_array('--dry-run', $argv, true)) {
        $orders->cancel($order);
    }
    echo "Order {$id} of {$order['total']} expired", PHP_EOL;
}
