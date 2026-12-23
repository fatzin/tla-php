<?php

return [
    'expire' => <<<'CASE'
        say($app->command('bin/expire.php', ['--dry-run', '2026-01-04']));
        say($app->command('bin/expire.php', ['2026-01-04']));
        say($app->command('bin/expire.php', []));
        say($app->get('/orders'));
        CASE,
];
