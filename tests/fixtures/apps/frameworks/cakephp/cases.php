<?php

return [
    'expire' => <<<'CASE'
        say($app->command('bin/cake.php', ['orders', 'expire', '2026-01-04', '--dry-run']));
        say($app->command('bin/cake.php', ['orders', 'expire', '2026-01-04']));
        say($app->command('bin/cake.php', ['orders', 'expire']));
        say($app->get('/orders'));
        CASE,
];
