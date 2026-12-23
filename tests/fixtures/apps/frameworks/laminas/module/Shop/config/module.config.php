<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\TableGateway\TableGateway;
use Laminas\Router\Http\Segment;

return [
    'router' => ['routes' => [
        'products' => ['type' => Segment::class, 'options' => ['route' => '/products[/:id]', 'constraints' => ['id' => '\d+'], 'defaults' => ['controller' => ProductsController::class]]],
        'take' => ['type' => Segment::class, 'options' => ['route' => '/products/:id/:action', 'constraints' => ['id' => '\d+', 'action' => 'take|take-safely'], 'defaults' => ['controller' => TakeController::class]]],
    ]],
    'controllers' => ['factories' => [
        ProductsController::class => static fn ($container) => new ProductsController(new TableGateway('products', $container->get(AdapterInterface::class))),
        TakeController::class => static fn ($container) => new TakeController($container->get(AdapterInterface::class)),
    ]],
    'view_manager' => ['strategies' => ['ViewJsonStrategy']],
];
