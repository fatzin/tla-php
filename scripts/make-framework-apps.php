<?php

declare(strict_types=1);

/*
 * Makes the applications that FrameworkAppsTest asks: the skeleton of each framework as its documentation says to install
 * it, with the shop of tests/fixtures/apps/frameworks/<name> on top. They go to tests/fixtures/apps/built, which is not in
 * the repository.
 *
 *   php scripts/make-framework-apps.php [--no-plugins] [name ...]
 *
 * With --no-plugins no code of a package runs: that of yii3 is then made by hand (composer dump-autoload in its directory).
 */

namespace TlaPhp\Scripts;

const APPS = [
    'slim' => ['slim/slim-skeleton:4.5.0', []],
    'codeigniter' => ['codeigniter4/appstarter', []],
    'cakephp' => ['cakephp/app:^5', []],
    'laminas' => ['laminas/laminas-mvc-skeleton', ['laminas/laminas-db', 'laminas/laminas-inputfilter', 'laminas/laminas-json']],
    'mezzio' => ['mezzio/mezzio-skeleton', ['laminas/laminas-servicemanager', 'mezzio/mezzio-fastroute', 'doctrine/dbal']],
    'yii2' => ['yiisoft/yii2-app-basic', []],
    'yii3' => ['yiisoft/app', ['yiisoft/db-mysql', 'yiisoft/cache']],
];

$apps = dirname(__DIR__) . '/tests/fixtures/apps';
$words = array_slice($argv, 1);
$hasPlugins = !in_array('--no-plugins', $words, true);
$names = array_values(array_diff($words, ['--no-plugins'])) ?: array_keys(APPS);
$quiet = '--no-scripts --no-plugins --no-interaction --ignore-platform-reqs --quiet';
// Composer refuses versions with a security advisory, and one more may come any day. These applications are for tests, and nobody can reach them.
putenv('COMPOSER_NO_SECURITY_BLOCKING=1');
$run = static function (string $command, string $directory): void {
    passthru('cd ' . escapeshellarg($directory) . " && {$command}", $status);
    if ($status !== 0) {
        fwrite(STDERR, "{$command} failed in {$directory}\n");
        exit(1);
    }
};
@mkdir("{$apps}/built");
foreach ($names as $name) {
    [$skeleton, $packages] = APPS[$name];
    $app = "{$apps}/built/{$name}";
    if (!is_dir("{$app}/vendor")) {
        $run("composer create-project {$skeleton} {$name} --no-dev {$quiet}", "{$apps}/built");
        if ($packages !== []) {
            $run('composer require ' . implode(' ', $packages) . " --update-no-dev {$quiet}", $app);
        }
    }
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$apps}/frameworks/{$name}", \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = "{$app}/" . substr($file->getPathname(), strlen("{$apps}/frameworks/{$name}/"));
        if (!in_array($path, ["{$app}/answers.json", "{$app}/cases.php"], true)) {
            @mkdir(dirname($path), 0o777, true);
            copy($file->getPathname(), $path);
        }
    }
    if (in_array($name, ['slim', 'laminas', 'mezzio', 'yii3'], true)) {
        // It has no migrations. This is where `tla new` looks for the tables.
        @mkdir("{$app}/database");
        copy("{$apps}/frameworks/schema.sql", "{$app}/database/schema.sql");
    }
    // What a plugin or the questions of an installer do.
    if ($name === 'laminas') {
        $package = json_decode((string) file_get_contents("{$app}/composer.json"), true, 512, JSON_THROW_ON_ERROR);
        $package['autoload']['psr-4'] += ['Shop\\' => 'module/Shop/src/'];
        file_put_contents("{$app}/composer.json", json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $run('composer dump-autoload --no-dev --no-scripts --no-plugins --quiet', $app);
    } elseif ($name === 'mezzio') {
        // It keeps what the files of config/ say, those of another day too.
        @unlink("{$app}/data/cache/config-cache.php");
        copy("{$app}/src/MezzioInstaller/Resources/config/container-laminas-servicemanager.php", "{$app}/config/container.php");
        copy("{$app}/src/MezzioInstaller/Resources/src/ConfigProvider.flat.php", "{$app}/src/App/src/ConfigProvider.php");
        $config = (string) file_get_contents("{$app}/config/config.php");
        if (!str_contains($config, 'FastRouteRouter')) {
            file_put_contents("{$app}/config/config.php", str_replace("    \\Mezzio\\ConfigProvider::class,", "    \\Mezzio\\Router\\FastRouteRouter\\ConfigProvider::class,\n    \\Mezzio\\ConfigProvider::class,", $config));
        }
    } elseif ($name === 'cakephp') {
        file_put_contents("{$app}/vendor/cakephp-plugins.php", "<?php\n\$baseDir = dirname(__DIR__);\nreturn ['plugins' => ['Migrations' => \$baseDir . '/vendor/cakephp/migrations/']];\n");
        file_put_contents("{$app}/config/plugins.php", "<?php\n\nreturn ['Migrations' => ['onlyCli' => true]];\n");
    } elseif ($name === 'yii2') {
        @mkdir("{$app}/runtime");
        // Its console asks for the modules of development in any other environment, and they are not installed.
        file_put_contents("{$app}/yii", str_replace("define('YII_ENV', 'dev')", "define('YII_ENV', 'prod')", (string) file_get_contents("{$app}/yii")));
        file_put_contents("{$app}/vendor/yiisoft/extensions.php", "<?php\n\nreturn [];\n");
    } elseif ($name === 'yii3' && $hasPlugins) {
        $run('composer dump-autoload --no-dev --no-scripts --no-interaction', $app);
    }
    echo "{$name}: ", substr($app, strlen(getcwd()) + 1), "\n";
}
