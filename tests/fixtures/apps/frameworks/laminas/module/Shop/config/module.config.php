<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Router\Http\Literal;
use Laminas\Router\Http\Method;
use Laminas\Router\Http\Segment;
use Laminas\ServiceManager\AbstractFactory\ReflectionBasedAbstractFactory;

return [
    'router' => ['routes' => [
        'products' => ['type' => Segment::class, 'options' => ['route' => '/products[/:id]', 'constraints' => ['id' => '\d+'], 'defaults' => ['controller' => ProductsController::class]]],
        'take' => ['type' => Segment::class, 'options' => ['route' => '/products/:id/:action', 'constraints' => ['id' => '\d+', 'action' => 'take|take-safely'], 'defaults' => ['controller' => TakeController::class]]],
        'register' => ['type' => Segment::class, 'options' => ['route' => '/:action', 'constraints' => ['action' => 'register|register-safely'], 'defaults' => ['controller' => UsersController::class]]],
        'login' => ['type' => Literal::class, 'options' => ['route' => '/login', 'defaults' => ['controller' => UsersController::class, 'action' => 'login', 'has_token' => true]]],
        'logout' => ['type' => Literal::class, 'options' => ['route' => '/logout', 'defaults' => ['controller' => UsersController::class, 'has_token' => true]], 'may_terminate' => false, 'child_routes' => [
            'send' => ['type' => Method::class, 'options' => ['verb' => 'post', 'defaults' => ['action' => 'logout']]],
        ]],
        'account' => ['type' => Literal::class, 'options' => ['route' => '/account', 'defaults' => ['controller' => UsersController::class, 'action' => 'account', 'needs_user' => true, 'has_token' => true]]],
        'orders' => ['type' => Segment::class, 'options' => ['route' => '/orders[/:id]', 'constraints' => ['id' => '\d+'], 'defaults' => ['controller' => OrdersController::class]]],
        'orders-safely' => ['type' => Segment::class, 'options' => ['route' => '/orders/:id/:action', 'constraints' => ['id' => '\d+', 'action' => 'state|cancel'], 'defaults' => ['controller' => OrdersController::class]]],
        'report' => ['type' => Segment::class, 'options' => ['route' => '/:action', 'constraints' => ['action' => 'report|broken'], 'defaults' => ['controller' => OrdersController::class]]],
    ]],
    'controllers' => ['factories' => [
        UsersController::class => ReflectionBasedAbstractFactory::class,
        OrdersController::class => ReflectionBasedAbstractFactory::class,
    ]],
    'view_manager' => [
        'strategies' => ['ViewJsonStrategy'],
        'template_path_stack' => [__DIR__ . '/../view'],
    ],
];
