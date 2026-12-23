<?php

return [
    'expire' => <<<'CASE'
        say($app->command('yii', ['orders:expire', '2026-01-04', '--dry-run']));
        say($app->command('yii', ['orders:expire', '2026-01-04']));
        say($app->get('/orders'));
        CASE,
];
