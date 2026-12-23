<?php

declare(strict_types=1);

use App\Session\CsrfMiddleware;
use App\Session\NeedUserMiddleware;
use App\Session\SessionMiddleware;
use App\Shop\Accounts;
use App\Shop\Orders;
use App\Shop\Products;
use Mezzio\Application;
use Mezzio\Helper\BodyParams\BodyParamsMiddleware;
use Mezzio\MiddlewareFactory;
use Psr\Container\ContainerInterface;

return static function (Application $app, MiddlewareFactory $factory, ContainerInterface $container): void {
    $app->get('/products', Products::class, 'products.list');
    $app->post('/products', [BodyParamsMiddleware::class, Products::class], 'products.add');
    $app->get('/products/{id:\d+}', Products::class, 'products.show');
    $app->post('/products/{id:\d+}/take', Products::class, 'products.take');
    $app->post('/products/{id:\d+}/take-safely', Products::class, 'products.take-safely');

    $app->post('/register', [BodyParamsMiddleware::class, Accounts::class], 'register');
    $app->post('/register-safely', [BodyParamsMiddleware::class, Accounts::class], 'register-safely');
    $form = [SessionMiddleware::class, BodyParamsMiddleware::class, CsrfMiddleware::class];
    $app->get('/login', [...$form, Accounts::class], 'login');
    $app->post('/login', [...$form, Accounts::class], 'login.send');
    $app->post('/logout', [...$form, Accounts::class], 'logout');
    $app->get('/account', [...$form, NeedUserMiddleware::class, Accounts::class], 'account');

    $app->get('/orders', Orders::class, 'orders.list');
    $app->post('/orders', [BodyParamsMiddleware::class, Orders::class], 'orders.add');
    $app->get('/orders/{id:\d+}', Orders::class, 'orders.show');
    $app->put('/orders/{id:\d+}', [BodyParamsMiddleware::class, Orders::class], 'orders.edit');
    $app->patch('/orders/{id:\d+}/state', [BodyParamsMiddleware::class, Orders::class], 'orders.edit-safely');
    $app->delete('/orders/{id:\d+}', Orders::class, 'orders.cancel');
    $app->post('/orders/{id:\d+}/cancel', Orders::class, 'orders.cancel-safely');
    $app->get('/report', Orders::class, 'report');
    $app->get('/broken', static fn () => throw new RuntimeException('This page is broken'), 'broken');
};
