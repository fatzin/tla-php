<?php

// Cancels the open orders before a day: php bin/expire.php [--dry-run] <day>
declare(strict_types=1);

use App\Shop\OrderRepository;
use DI\ContainerBuilder;
use Psr\Log\LoggerInterface;

require __DIR__ . '/../vendor/autoload.php';

$builder = new ContainerBuilder();
foreach (['settings', 'dependencies', 'repositories'] as $part) {
    (require __DIR__ . "/../app/{$part}.php")($builder);
}
$container = $builder->build();

$options = getopt('n', ['dry-run'], $next);
$day = $argv[$next] ?? null;
if ($day === null) {
    fwrite(STDERR, "Which day?\n");
    exit(2);
}
$orders = $container->get(OrderRepository::class);
$count = 0;
foreach ($orders->findOpen($day) as $id => $order) {
    if ($options === []) {
        $orders->cancel($order);
        $container->get(LoggerInterface::class)->info('An order expired', ['id' => $id]);
    }
    printf("Order %d of %s expired\n", $id, $order['total']);
    $count++;
}
echo $count === 1 ? '1 order' : "{$count} orders", PHP_EOL;
