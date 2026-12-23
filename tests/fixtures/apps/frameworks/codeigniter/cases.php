<?php

return [
    'expire' => <<<'CASE'
        say($app->command('spark', ['orders:expire', '2026-01-04', '--dry-run']));
        say($app->command('spark', ['orders:expire', '2026-01-04']));
        say($app->command('spark', ['orders:expire']));
        say($app->get('/orders'));
        CASE,
];
