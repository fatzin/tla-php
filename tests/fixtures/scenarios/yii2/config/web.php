<?php

return [
    'id' => 'school',
    'basePath' => dirname(__DIR__),
    'params' => ['adminEmail' => 'office@example.com'],
    'components' => [
        'db' => ['class' => 'yii\db\Connection', 'dsn' => 'mysql:host=localhost;dbname=school', 'username' => 'school', 'password' => '', 'charset' => 'utf8mb4'],
        'cache' => ['class' => 'yii\caching\FileCache'],
        'mutex' => ['class' => 'yii\mutex\MysqlMutex'],
        'queue' => ['class' => 'yii\queue\redis\Queue', 'attempts' => 3],
        'gateway' => ['class' => 'app\services\Gateway', 'currency' => 'EUR'],
        'urlManager' => ['enablePrettyUrl' => true, 'showScriptName' => false],
    ],
];
