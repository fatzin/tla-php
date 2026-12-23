<?php

declare(strict_types=1);

use App\Repository\CouponRepository;
use App\Repository\PdoCouponRepository;
use Psr\Container\ContainerInterface;

use function DI\autowire;

return [
    'settings' => ['dsn' => 'mysql:host=localhost;dbname=shop', 'user' => 'shop', 'password' => ''],
    PDO::class => function (ContainerInterface $container): PDO {
        $settings = $container->get('settings');

        return new PDO($settings['dsn'], $settings['user'], $settings['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    },
    CouponRepository::class => autowire(PdoCouponRepository::class),
];
