# Laminas and Slim

This page is about calling a class of the application, with stand-ins for the framework. To send requests to the whole application, with its real `vendor/`, Mezzio included, see [Checking a route](../routes.md).

## Slim 4

The routes run: a scenario builds the application and gives it a request. PHP-DI, middleware and PSR-7 are modelled, with PDO, Doctrine or Eloquent behind them.

<!-- tla: exit 12 -->
```php
<?php

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

#[Scenario]
class RedeemScenario
{
    public function setUp(): void
    {
        Model::table('coupons', ['id' => 'integer', 'code' => 'string', 'uses_left' => 'integer'], unique: [['code']]);
        Model::table('redemptions', ['id' => 'integer', 'code' => 'string']);
        Model::insert('coupons', ['code' => 'WELCOME', 'uses_left' => 1]);
    }

    #[Process(times: 2)]
    public function redeem(PDO $pdo): void
    {
        // In your application: $app = require __DIR__ . '/../app/app.php';
        $app = AppFactory::create();
        $app->post('/coupons/{code}/redeem', function ($request, $response, array $args) use ($pdo) {
            $query = $pdo->prepare('SELECT uses_left FROM coupons WHERE code = ?');
            $query->execute([$args['code']]);
            if ((int) $query->fetchColumn() < 1) {
                return $response->withStatus(409);
            }
            $pdo->prepare('UPDATE coupons SET uses_left = uses_left - 1 WHERE code = ?')->execute([$args['code']]);
            $pdo->prepare('INSERT INTO redemptions (code) VALUES (?)')->execute([$args['code']]);

            return $response->withStatus(201);
        });
        $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/coupons/WELCOME/redeem'));
    }

    #[Invariant]
    public function theCouponIsUsedOnce(): bool
    {
        return count(Model::rows('redemptions')) <= 1;
    }
}
```

Slim has no conventions for its container or its tables. Give the definitions as your application does, in `boot()` or in the file that builds the application, and the tables
with `Model::table()`, unless Doctrine or Laravel migrations make them. `$app->run()` is refused, since it reads the request of a web server: call `$app->handle()`.

Example: [tests/fixtures/scenarios/slim](../../tests/fixtures/scenarios/slim).

## Laminas

laminas-db (the adapter, `Sql`, `TableGateway`, hydrating result sets, transactions) and the service manager with its factories are modelled. Bind your services to it:

```php
public function boot(Container $container): void // TlaPhp\Php\Container
{
    $config = require __DIR__ . '/../module/Auction/config/module.config.php';
    $services = new ServiceManager($config['service_manager']);
    $container->bind(BidService::class, fn () => $services->get(BidService::class));
}
```

There are no migrations to read, so `setUp()` makes the tables with `Model::table()`. Mail, forms, the MVC events and features of table gateways are refused.

- **laminas-db has no `FOR UPDATE`** in `Select`: send it as text with `$adapter->query($sql, $parameters)`.
- **`update()` of a gateway** returns the number of rows, which is 0 in MySQL when the values were the same.
- **`beginTransaction()` twice** is counted, and no savepoint: a rollback inside undoes everything.

Example: [tests/fixtures/scenarios/laminas](../../tests/fixtures/scenarios/laminas).
