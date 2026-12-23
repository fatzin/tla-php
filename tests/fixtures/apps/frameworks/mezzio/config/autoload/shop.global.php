<?php

declare(strict_types=1);

use App\Shop\Products;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

return ['dependencies' => ['factories' => [
    Connection::class => static fn () => DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => 'db', 'dbname' => 'app', 'user' => 'app', 'password' => 'app', 'charset' => 'utf8mb4']),
    Products::class => static fn ($container) => new Products($container->get(Connection::class)),
]]];
