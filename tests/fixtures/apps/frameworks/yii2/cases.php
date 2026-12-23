<?php

return [
    'expire' => <<<'CASE'
        say($app->command('yii', ['order/expire', '2026-01-04', '--dryRun=1']));
        say($app->command('yii', ['order/expire', '2026-01-04']));
        say($app->command('yii', ['order/expire']));
        say($app->get('/orders'));
        CASE,
];
