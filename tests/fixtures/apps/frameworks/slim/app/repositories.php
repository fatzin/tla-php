<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Psr\Http\Message\ResponseFactoryInterface;
use Slim\Psr7\Factory\ResponseFactory;

use function DI\autowire;

return function (ContainerBuilder $containerBuilder) {
    $containerBuilder->addDefinitions([
        PDO::class => static fn () => new PDO('mysql:host=db;dbname=app;charset=utf8mb4', 'app', 'app', [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]),
        ResponseFactoryInterface::class => autowire(ResponseFactory::class),
    ]);
};
