<?php

declare(strict_types=1);

use App\Shop\Products;
use Slim\App;

return function (App $app) {
    $app->get('/products', [Products::class, 'list']);
    $app->get('/products/{id:[0-9]+}', [Products::class, 'show']);
    $app->post('/products', [Products::class, 'add']);
    $app->post('/products/{id:[0-9]+}/take', [Products::class, 'take']);
    $app->post('/products/{id:[0-9]+}/take-safely', [Products::class, 'takeSafely']);
};
