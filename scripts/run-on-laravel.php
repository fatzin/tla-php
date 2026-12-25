<?php

declare(strict_types=1);

/*
 * Runs the scenarios of a Laravel application for real: the framework itself, MySQL, Redis and one
 * operating-system process for each #[Process], with random pauses before each statement, commit and use
 * of the cache. What `tla php` says is shown next to what happened.
 *
 *   mkdir laravel && composer require --working-dir=laravel laravel/framework predis/predis
 *   LARAVEL_APP=laravel MYSQL_HOST=127.0.0.1 REDIS_HOST=127.0.0.1 \
 *       php scripts/run-on-laravel.php tests/fixtures/scenarios/locks-laravel scenarios/Locks.php [--rounds=300]
 *
 * It DROPS and creates the database `tla_php_run` and FLUSHES database 9 of Redis. Needs pcntl and posix.
 * Exits with 1 when a scenario that `tla php` finds correct fails, or the other way round. Only the first
 * of these is proof of a mistake: a rare schedule may not come up in the rounds, so try more of them.
 *
 * For scenarios with setUp(), #[Process], #[Invariant] and #[AtEnd], without a queue, #[Bind] and crashes.
 */

namespace TlaPhp\Php {
    /** The real side of what a scenario writes down: a table, on a connection of its own. */
    final class Model
    {
        public static ?\PDO $connection = null;

        public static function record(string $list, mixed $value = null): void
        {
            self::$connection->prepare('INSERT INTO tla_records (list, value) VALUES (?, ?)')->execute([$list, json_encode($value)]);
        }

        /** @return list<mixed> */
        public static function recorded(string $list): array
        {
            $query = self::$connection->prepare('SELECT value FROM tla_records WHERE list = ? ORDER BY id');
            $query->execute([$list]);
            return array_map(static fn (string $value) => json_decode($value, true), $query->fetchAll(\PDO::FETCH_COLUMN));
        }

        public static function step(string $what = ''): void
        {
            \pause();
        }
    }
}

namespace {
    use Illuminate\Config\Repository;
    use Illuminate\Foundation\Application;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use TlaPhp\Php\Attribute\AtEnd;
    use TlaPhp\Php\Attribute\Bind;
    use TlaPhp\Php\Attribute\Invariant;
    use TlaPhp\Php\Attribute\Process;
    use TlaPhp\Php\Attribute\Scenario;
    use TlaPhp\Php\Model;

    const DATABASE = 'tla_php_run';

    $rounds = 300;
    $paths = [];
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--rounds=(\d+)$/', $argument, $match) === 1) {
            $rounds = (int) $match[1];
        } else {
            $paths[] = $argument;
        }
    }
    if (count($paths) !== 2 || getenv('LARAVEL_APP') === false) {
        fwrite(STDERR, "Usage: LARAVEL_APP=directory php scripts/run-on-laravel.php APPLICATION SCENARIOS.php [--rounds=300]\n");
        exit(2);
    }
    [$directory, $file] = $paths;
    [$mysql, $redis] = [getenv('MYSQL_HOST') ?: '127.0.0.1', getenv('REDIS_HOST') ?: '127.0.0.1'];
    [$user, $password] = [getenv('MYSQL_USER') ?: 'root', getenv('MYSQL_PASSWORD') ?: ''];

    $loader = require getenv('LARAVEL_APP') . '/vendor/autoload.php';
    $loader->addPsr4('App\\', "{$directory}/app/");
    $loader->addPsr4('TlaPhp\\Php\\Attribute\\', __DIR__ . '/../src/Php/Attribute/');

    /** Lets the others go first, or not. Only the processes of a scenario pause. */
    function pause(): void
    {
        global $isProcess;
        if ($isProcess && mt_rand(0, 3) > 0) {
            usleep(mt_rand(0, 4000));
        }
    }

    $connect = static fn (string $database = DATABASE) => new PDO("mysql:host={$mysql}" . ($database === '' ? '' : ";dbname={$database}"), $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connect('')->exec('DROP DATABASE IF EXISTS ' . DATABASE . '; CREATE DATABASE ' . DATABASE);

    $app = new Application(sys_get_temp_dir());
    $app->instance('config', new Repository([
        'app' => ['key' => str_repeat('k', 32), 'cipher' => 'AES-256-CBC', 'env' => 'testing', 'timezone' => 'UTC'],
        'database' => [
            'default' => 'mysql',
            'connections' => ['mysql' => ['driver' => 'mysql', 'host' => $mysql, 'database' => DATABASE, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '']],
            'redis' => ['client' => 'predis', 'default' => ['host' => $redis, 'port' => 6379, 'database' => 9]],
        ],
        'cache' => ['default' => 'redis', 'prefix' => '', 'stores' => ['redis' => ['driver' => 'redis', 'connection' => 'default']]],
    ]));
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    foreach ([Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\Redis\RedisServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class] as $provider) {
        $app->register($provider);
    }
    if (class_exists(App\Providers\AppServiceProvider::class)) {
        $app->register(App\Providers\AppServiceProvider::class);
    }
    $app->boot();

    foreach (glob("{$directory}/database/migrations/*.php") as $migration) {
        $known = get_declared_classes();
        $made = require $migration;
        // Migrations of before Laravel 9 have a name.
        foreach (is_object($made) ? [$made] : array_map(static fn (string $class) => new $class(), array_diff(get_declared_classes(), $known)) as $one) {
            $one->up();
        }
    }
    DB::statement('CREATE TABLE tla_records (id INT AUTO_INCREMENT PRIMARY KEY, list VARCHAR(50), value TEXT)');
    $tables = array_map(static fn (object $row) => current((array) $row), DB::select('SHOW TABLES'));

    $known = get_declared_classes();
    require "{$directory}/{$file}";
    $classes = array_diff(get_declared_classes(), $known);

    $verdicts = [];
    exec('cd ' . escapeshellarg($directory) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/tla') . ' php ' . escapeshellarg($file) . ' --json', $output);
    foreach (json_decode(implode("\n", $output), true)['scenarios'] ?? [] as $scenario) {
        $verdicts[ltrim(strrchr('\\' . $scenario['scenario'], '\\'), '\\')] = $scenario['status'];
    }

    /** Runs one process of a scenario and never comes back. */
    $run = static function (object $scenario, string $method, string $isolation, float $start) use ($app, $connect): never {
        mt_srand(getmypid());
        $GLOBALS['isProcess'] = true;
        Model::$connection = $connect();
        DB::statement("SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}");
        DB::connection()->beforeExecuting(static fn () => pause());
        $app['events']->listen(Illuminate\Database\Events\TransactionCommitting::class, static fn () => pause());
        Cache::extend('pausing', static fn () => Cache::repository(new class ($app['redis'], '', 'default') extends Illuminate\Cache\RedisStore {
            public function get($key) { pause(); return parent::get($key); }
            public function put($key, $value, $seconds) { pause(); return parent::put($key, $value, $seconds); }
            public function forget($key) { pause(); return parent::forget($key); }
        }));
        $app['config']->set('cache.stores.redis.driver', 'pausing');
        Cache::forgetDriver('redis');
        while (microtime(true) < $start) {
            usleep(50);
        }
        // Requests do not arrive together.
        usleep(mt_rand(0, 1) * mt_rand(0, 15000));
        try {
            $app->call([$scenario, $method]);
        } catch (Throwable $error) {
            Model::record('__errors', $error::class);
        }
        // Without destructors: they would close connections that the parent uses.
        posix_kill(getmypid(), SIGKILL);
        exit;
    };

    $isDifferent = false;
    foreach ($classes as $class) {
        $reflection = new ReflectionClass($class);
        $attribute = $reflection->getAttributes(Scenario::class)[0] ?? null;
        if ($attribute === null) {
            continue;
        }
        $attribute = $attribute->newInstance();
        if ($reflection->getAttributes(Bind::class) !== [] || $attribute->crashes > 0) {
            printf("%-9s %-32s it has #[Bind] or crashes\n", 'skipped', $reflection->getShortName());
            continue;
        }
        $isolation = $attribute->isolation ?? 'repeatable read';
        $having = static fn (string $name) => array_filter($reflection->getMethods(), static fn (ReflectionMethod $method) => $method->getAttributes($name) !== []);
        $failures = [];
        $errors = [];
        for ($round = 0; $round < $rounds; $round++) {
            Model::$connection = $connect();
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ($tables as $table) {
                DB::statement("TRUNCATE `{$table}`");
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            Cache::flush();
            $scenario = new $class();
            if ($reflection->hasMethod('setUp')) {
                $app->call([$scenario, 'setUp']);
            }
            // Each process opens connections of its own.
            DB::purge();
            $app['redis']->purge('default');
            Cache::forgetDriver('redis');
            $start = microtime(true) + 0.004;
            $children = [];
            foreach ($having(Process::class) as $method) {
                for ($i = $method->getAttributes(Process::class)[0]->newInstance()->times; $i > 0; $i--) {
                    $child = pcntl_fork();
                    if ($child === 0) {
                        $run($scenario, $method->getName(), $isolation, $start);
                    }
                    $children[] = $child;
                }
            }
            foreach ($children as $child) {
                pcntl_waitpid($child, $status);
            }
            Model::$connection = $connect();
            DB::purge();
            foreach (Model::recorded('__errors') as $error) {
                $errors[$error] = ($errors[$error] ?? 0) + 1;
            }
            foreach ([...$having(Invariant::class), ...$having(AtEnd::class)] as $method) {
                if (!$app->call([$scenario, $method->getName()])) {
                    $failures[$method->getName()] = ($failures[$method->getName()] ?? 0) + 1;
                }
            }
        }
        if (isset($errors[Illuminate\Contracts\Container\BindingResolutionException::class])) {
            printf("%-9s %-32s it needs more than the database and the cache\n", 'skipped', $reflection->getShortName());
            continue;
        }
        $verdict = $verdicts[$reflection->getShortName()] ?? 'nothing';
        $isSame = $verdict === ($failures === [] ? 'ok' : 'violation');
        $isDifferent = $isDifferent || !$isSame;
        $what = [];
        foreach ($failures as $name => $count) {
            $what[] = "{$name}() fails {$count} times";
        }
        foreach ($errors as $name => $count) {
            $what[] = "{$count} " . substr(strrchr('\\' . $name, '\\'), 1);
        }
        printf("%-9s %-32s %-16s tla php: %-9s  in %d rounds: %s\n", $isSame ? 'same' : 'DIFFERENT', $reflection->getShortName(), $isolation, $verdict, $rounds, $what === [] ? 'nothing fails' : implode(', ', $what));
    }
    exit($isDifferent ? 1 : 0);
}
