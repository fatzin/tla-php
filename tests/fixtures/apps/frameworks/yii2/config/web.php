<?php

return [
    'id' => 'shop',
    'basePath' => dirname(__DIR__),
    'components' => [
        'request' => ['cookieValidationKey' => 'of a test, and no secret', 'parsers' => ['application/json' => \yii\web\JsonParser::class]],
        'response' => ['format' => \yii\web\Response::FORMAT_JSON],
        'cache' => ['class' => \yii\caching\FileCache::class],
        'user' => ['identityClass' => \app\models\User::class, 'loginUrl' => ['user/login']],
        'db' => require __DIR__ . '/db.php',
        // Without its own cache in a file, whose steps every order of two requests would have.
        'urlManager' => ['cache' => false, 'enablePrettyUrl' => true, 'enableStrictParsing' => true, 'showScriptName' => false, 'rules' => [
            'GET products' => 'product/index',
            'POST products' => 'product/create',
            'GET products/<id:\d+>' => 'product/view',
            'POST products/<id:\d+>/take' => 'product/take',
            'POST products/<id:\d+>/take-safely' => 'product/take-safely',
            'POST <action:register|register-safely>' => 'registration/<action>',
            '<action:login|logout|account>' => 'user/<action>',
            'GET orders' => 'order/index',
            'POST orders' => 'order/create',
            'GET orders/<id:\d+>' => 'order/view',
            'PUT orders/<id:\d+>' => 'order/update',
            'PATCH orders/<id:\d+>/state' => 'order/update-safely',
            'DELETE orders/<id:\d+>' => 'order/delete',
            'POST orders/<id:\d+>/cancel' => 'order/cancel-safely',
            'GET <action:report|broken>' => 'order/<action>',
        ]],
    ],
];
