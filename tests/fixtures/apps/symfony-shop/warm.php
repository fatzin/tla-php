<?php

// Builds var/cache/prod, as `APP_ENV=prod php bin/console cache:clear` does.
require __DIR__ . '/vendor/autoload.php';
(new Symfony\Component\Filesystem\Filesystem())->remove(__DIR__ . '/var/cache');
$console = new Symfony\Bundle\FrameworkBundle\Console\Application(new App\Kernel('prod', false));
exit($console->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'cache:warmup'])));
