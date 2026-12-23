<?php

declare(strict_types=1);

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
};
