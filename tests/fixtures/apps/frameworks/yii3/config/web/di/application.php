<?php

declare(strict_types=1);

use App\Web\NotFound\NotFoundHandler;
use Yiisoft\Definitions\DynamicReference;
use Yiisoft\Definitions\Reference;
use Yiisoft\ErrorHandler\Middleware\ErrorCatcher;
use Yiisoft\Input\Http\HydratorAttributeParametersResolver;
use Yiisoft\Input\Http\RequestInputParametersResolver;
use Yiisoft\Middleware\Dispatcher\CompositeParametersResolver;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\ParametersResolverInterface;
use Yiisoft\RequestProvider\RequestCatcherMiddleware;
use Yiisoft\Router\Middleware\Router;
use Yiisoft\Yii\Http\Application;

return [
    Application::class => ['__construct()' => [
        'dispatcher' => DynamicReference::to(['class' => MiddlewareDispatcher::class, 'withMiddlewares()' => [[ErrorCatcher::class, RequestCatcherMiddleware::class, Router::class]]]),
        'fallbackHandler' => Reference::to(NotFoundHandler::class),
    ]],
    ParametersResolverInterface::class => ['class' => CompositeParametersResolver::class, '__construct()' => [Reference::to(HydratorAttributeParametersResolver::class), Reference::to(RequestInputParametersResolver::class)]],
];
