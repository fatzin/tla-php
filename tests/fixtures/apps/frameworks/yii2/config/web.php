<?php

return [
    'id' => 'shop',
    'basePath' => dirname(__DIR__),
    'components' => [
        'request' => ['enableCsrfValidation' => false, 'enableCookieValidation' => false, 'parsers' => ['application/json' => \yii\web\JsonParser::class]],
        'response' => ['format' => \yii\web\Response::FORMAT_JSON],
        'cache' => ['class' => \yii\caching\FileCache::class],
        'db' => require __DIR__ . '/db.php',
        'urlManager' => ['enablePrettyUrl' => true, 'enableStrictParsing' => true, 'showScriptName' => false, 'rules' => [
            'GET products' => 'product/index',
            'POST products' => 'product/create',
            'GET products/<id:\d+>' => 'product/view',
            'POST products/<id:\d+>/take' => 'product/take',
            'POST products/<id:\d+>/take-safely' => 'product/take-safely',
        ]],
    ],
];
