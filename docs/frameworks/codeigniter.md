# CodeIgniter 4

This page is about calling a class of the application, with stand-ins for CodeIgniter. To send requests to the whole application, with its real `vendor/`, see [Checking a route](../routes.md).

Tables come from `app/Database/Migrations`, settings from `app/Config` and `.env`, services from `app/Config/Services.php`.

<!-- tla: exit 12 -->
```php
<?php

use CodeIgniter\Model;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model as Scene;

class ShowModel extends Model
{
    protected $table = 'shows';
    protected $allowedFields = ['title', 'seats_left'];
}

class TicketModel extends Model
{
    protected $table = 'tickets';
    protected $allowedFields = ['show_id', 'email'];
}

class TicketOffice
{
    public function sell(int $show, string $email): bool
    {
        $db = db_connect();
        $db->transStart();
        $row = model(ShowModel::class)->find($show);
        if ($row['seats_left'] < 1) {
            $db->transRollback();

            return false;
        }
        model(ShowModel::class)->update($show, ['seats_left' => $row['seats_left'] - 1]);
        model(TicketModel::class)->insert(['show_id' => $show, 'email' => $email]);
        $db->transComplete();

        return $db->transStatus();
    }
}

#[Scenario]
class SellScenario
{
    public function setUp(): void
    {
        Scene::table('shows', ['id' => 'integer', 'title' => 'string', 'seats_left' => 'integer']);
        Scene::table('tickets', ['id' => 'integer', 'show_id' => 'integer', 'email' => 'string']);
        model(ShowModel::class)->insert(['title' => 'Hamlet', 'seats_left' => 1]);
    }

    #[Process(times: 2)]
    public function buy(TicketOffice $office): void
    {
        $office->sell(1, 'ana@example.com');
    }

    #[Invariant]
    public function noSeatIsSoldTwice(): bool
    {
        return model(TicketModel::class)->countAllResults() <= 1;
    }
}
```

The fix is one statement that decides, and its number of rows:

<!-- tla: exit 0; replaces TicketOffice::sell -->
```php
public function sell(int $show, string $email): bool
{
    $db = db_connect();
    $db->transStart();
    $db->table('shows')->where('id', $show)->where('seats_left >', 0)->set('seats_left', 'seats_left - 1', false)->update();
    if ($db->affectedRows() !== 1) {
        $db->transRollback();

        return false;
    }
    model(TicketModel::class)->insert(['show_id' => $show, 'email' => $email]);
    $db->transComplete();

    return $db->transStatus();
}
```

## A controller

```php
#[Process(times: 2)]
public function buy(): void
{
    service('request')->setGlobal('post', ['show' => '1', 'email' => 'ana@example.com']);
    $controller = new Tickets();
    $controller->initController(service('request'), service('response'), service('logger'));
    $controller->create();
}
```

## What is modelled

Models with their rules, events and entities, the query builder, transactions, migrations, the cache, `service()`, `config()`, requests and JSON responses.

## Good to know

- **`transStart()` locks nothing.** It makes the statements one unit, and two requests still read the same row. CodeIgniter has no `lockForUpdate()`: send
  `SELECT ... FOR UPDATE` with `$db->query()`, or let one UPDATE decide.
- **Errors of the database** throw or not, depending on `DBDebug`. Without it, a duplicate key makes `insert()` return false, and code that does not look at it goes on.
- **`is_unique`** is a query before the insert: two requests pass it. It needs a unique key as well.
- **`strictOn`** decides if MySQL cuts a text that is too long. The model follows it.

## What is refused

Validation rules that are closures, `helper()` files that are not read, formats other than JSON, `insert ... select` of the builder, RedisHandler commands of your own.

Examples: [tests/fixtures/scenarios/codeigniter](../../tests/fixtures/scenarios/codeigniter).
