<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

$builder = new ContainerBuilder();
$builder->addDefinitions(__DIR__ . '/container.php');
AppFactory::setContainer($builder->build());

$app = AppFactory::create();
$app->addBodyParsingMiddleware();
(require __DIR__ . '/routes.php')($app);
$app->addRoutingMiddleware();
$app->addErrorMiddleware(false, true, true);

return $app;
