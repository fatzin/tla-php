<?php

declare(strict_types=1);

use App\Session\CsrfMiddleware;
use App\Session\NeedUserMiddleware;
use App\Session\SessionMiddleware;
use App\Shop\Accounts;
use App\Shop\OrderGateway;
use App\Shop\Orders;
use App\Shop\Products;
use App\Shop\ReportCache;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Laminas\ServiceManager\AbstractFactory\ReflectionBasedAbstractFactory;

return ['dependencies' => ['factories' => [
    Connection::class => static fn () => DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => 'db', 'dbname' => 'app', 'user' => 'app', 'password' => 'app', 'charset' => 'utf8mb4']),
    Products::class => static fn ($container) => new Products($container->get(Connection::class)),
    ReportCache::class => static fn () => new ReportCache('data/cache'),
    Accounts::class => ReflectionBasedAbstractFactory::class,
    Orders::class => ReflectionBasedAbstractFactory::class,
    OrderGateway::class => ReflectionBasedAbstractFactory::class,
    SessionMiddleware::class => ReflectionBasedAbstractFactory::class,
    CsrfMiddleware::class => ReflectionBasedAbstractFactory::class,
    NeedUserMiddleware::class => ReflectionBasedAbstractFactory::class,
]]];
