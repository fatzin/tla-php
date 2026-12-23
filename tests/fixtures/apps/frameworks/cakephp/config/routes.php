<?php

use App\Middleware\NeedUserMiddleware;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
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
        $builder->post('/register', ['controller' => 'Users', 'action' => 'register']);
        $builder->post('/register-safely', ['controller' => 'Users', 'action' => 'registerSafely']);

        $builder->get('/orders', ['controller' => 'Orders', 'action' => 'index']);
        $builder->post('/orders', ['controller' => 'Orders', 'action' => 'add']);
        $builder->get('/orders/{id}', ['controller' => 'Orders', 'action' => 'view'])->setPass(['id'])->setPatterns(['id' => '\d+']);
        $builder->put('/orders/{id}', ['controller' => 'Orders', 'action' => 'edit'])->setPass(['id']);
        $builder->patch('/orders/{id}/state', ['controller' => 'Orders', 'action' => 'editSafely'])->setPass(['id']);
        $builder->delete('/orders/{id}', ['controller' => 'Orders', 'action' => 'delete'])->setPass(['id']);
        $builder->post('/orders/{id}/cancel', ['controller' => 'Orders', 'action' => 'cancelSafely'])->setPass(['id']);
        $builder->get('/report', ['controller' => 'Orders', 'action' => 'report']);
        $builder->get('/broken', ['controller' => 'Orders', 'action' => 'broken']);
    });
    $routes->registerMiddleware('csrf', new CsrfProtectionMiddleware(['httponly' => true]));
    $routes->registerMiddleware('user', new NeedUserMiddleware());
    $routes->scope('/', function (RouteBuilder $builder): void {
        $builder->applyMiddleware('csrf');
        $builder->connect('/login', ['controller' => 'Users', 'action' => 'login'])->setMethods(['GET', 'POST']);
        $builder->post('/logout', ['controller' => 'Users', 'action' => 'logout']);
        $builder->scope('/', function (RouteBuilder $builder): void {
            $builder->applyMiddleware('user');
            $builder->get('/account', ['controller' => 'Users', 'action' => 'account']);
        });
    });
};
