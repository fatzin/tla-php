<?php

// Cancels the open orders before a day: php bin/expire.php <day> [--dry-run]
declare(strict_types=1);

use Shop\OrdersTable;

chdir(dirname(__DIR__));
require 'vendor/autoload.php';

if ($argc < 2) {
    fputs(STDERR, "Which day?\n");
    exit(1);
}
$orders = (require 'config/container.php')->get(OrdersTable::class);
foreach ($orders->findOpen($argv[1]) as $id) {
    $order = $orders->find($id);
    if (($argv[2] ?? '') !== '--dry-run') {
        $orders->cancel($order);
    }
    fprintf(STDOUT, "Order %d of %.2f expired\n", $id, $order['total']);
}
