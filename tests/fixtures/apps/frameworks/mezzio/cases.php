<?php

return [
    'expire' => <<<'CASE'
        say($app->command('bin/expire.php', ['2026-01-04', '--dry-run']));
        say($app->command('bin/expire.php', ['2026-01-04']));
        say($app->command('bin/expire.php', ['yesterday']));
        say($app->get('/orders'));
        CASE,
];
