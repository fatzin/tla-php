<?php

use Cake\Routing\Route\DashedRoute;
use Cake\Routing\RouteBuilder;

return function (RouteBuilder $routes): void {
    $routes->setRouteClass(DashedRoute::class);
    $routes->scope('/', function (RouteBuilder $builder): void {
        $builder->setExtensions(['json']);
        $builder->get('/products', ['controller' => 'Products', 'action' => 'index']);
        $builder->get('/products/{id}', ['controller' => 'Products', 'action' => 'view'])->setPass(['id'])->setPatterns(['id' => '\d+']);
        $builder->post('/products', ['controller' => 'Products', 'action' => 'add']);
        $builder->post('/products/{id}/take', ['controller' => 'Products', 'action' => 'take'])->setPass(['id']);
        $builder->post('/products/{id}/take-safely', ['controller' => 'Products', 'action' => 'takeSafely'])->setPass(['id']);
    });
};
