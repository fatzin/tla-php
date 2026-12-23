<?php

declare(strict_types=1);

use App\Shop\Middleware\CsrfMiddleware;
use App\Shop\Middleware\NeedUserMiddleware;
use App\Shop\Middleware\StartSessionMiddleware;
use App\Shop\Orders;
use App\Shop\Products;
use App\Shop\Users;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app) {
    $app->get('/products', [Products::class, 'list']);
    $app->get('/products/{id:[0-9]+}', [Products::class, 'show']);
    $app->post('/products', [Products::class, 'add']);
    $app->post('/products/{id:[0-9]+}/take', [Products::class, 'take']);
    $app->post('/products/{id:[0-9]+}/take-safely', [Products::class, 'takeSafely']);

    $app->post('/register', [Users::class, 'register']);
    $app->post('/register-safely', [Users::class, 'registerSafely']);
    $app->group('', function (RouteCollectorProxy $group) {
        $group->get('/login', [Users::class, 'loginForm'])->setName('login');
        $group->post('/login', [Users::class, 'login']);
        $group->post('/logout', [Users::class, 'logout']);
        $group->get('/account', [Users::class, 'account'])->setName('account')->add(NeedUserMiddleware::class);
    })->add(CsrfMiddleware::class)->add(StartSessionMiddleware::class);

    $app->group('/orders', function (RouteCollectorProxy $group) {
        $group->get('', [Orders::class, 'list']);
        $group->post('', [Orders::class, 'add']);
        $group->get('/{id:[0-9]+}', [Orders::class, 'show']);
        $group->put('/{id:[0-9]+}', [Orders::class, 'edit']);
        $group->patch('/{id:[0-9]+}/state', [Orders::class, 'editSafely']);
        $group->delete('/{id:[0-9]+}', [Orders::class, 'cancel']);
        $group->post('/{id:[0-9]+}/cancel', [Orders::class, 'cancelSafely']);
    });
    $app->get('/report', [Orders::class, 'report']);
    $app->get('/broken', fn () => throw new RuntimeException('This page is broken'));
};
