# Checking a route

Somebody clicks twice, or two people want the last seat. In both cases two requests arrive at the same time, and so a scenario can be just that: two requests to a route.

```bash
tla routes
tla new 'POST /slots/{id}/take'
tla php scenarios/PostSlotsTakeScenario.php
```

The request goes through the whole application: routes, middleware, security, controllers, API Platform, listeners, validation, the ORM. That is the real code from your `vendor/`,
interpreted. Only what is outside of PHP is a model: the database, the queue, the cache, locks, files, the clock, and other servers.

So the packages of the project have to be installed (`composer install`). Nothing else has to run.

## From the tests you have

A feature test of Laravel already has the rows, the login and the request. So there is nothing to write:

```console
$ tla tests
412 tests, 87 tests that may send a request that changes something. Each request is sent twice at the same time, in every order.
LOOK     POST /api/products/1/take  tests/Feature/ShopTest.php:28
         in this order only: POST /api/products/1/take: 200
         only one after the other: POST /api/products/1/take: 409 sold out
  ...
ok       POST /api/orders  tests/Feature/ShopTest.php:40
```

There was one product left, and both requests got it. The steps that lead there come after these lines.

Each test runs up to the request, on the database, cache and queue that `.env` says and not on those of `phpunit.xml`: a race of MySQL cannot be seen on SQLite in memory. What the test asserts
before the request counts, and what comes after it is not looked at. A test with several requests is run again for each of them.

Not every `LOOK` is a bug. A second click on "delete" that gets 204 instead of 404 does no harm, and a history with two lines may not either. When it matters, `tla new` writes a scenario for that route,
where you can say what must be true.

What it cannot do yet:

- Tests of Pest, and of other frameworks than Laravel. Mocks of PHPUnit (`createMock()`) are refused; Mockery and the fakes of Laravel work.
- With `#[DataProvider]` only the first set of data is used.
- Limits of `throttle` are left out, and no request needs the token of a form.
- No other server answers. Where a test has no `Http::fake()`, the connection fails.
- Tests that expect a database that somebody filled before find an empty one.

Without such tests, start from a route:

## 1. Which routes there are

```console
$ tla routes
35 routes. Those where two requests at the same time may matter come first: a guess from the text of the code, not errors that were found.

  1. POST /slots/{id}/take
     App\Controller\SlotController::take()
     - decides by what it read (line 16) and then writes (->flush(), line 17) without a lock: two at the same time may both pass
     tla new 'POST /slots/{id}/take'
  ...
```

The application's own router says them, so attributes, resources, groups, prefixes and API Platform are all there. An application without a router lists its pages: `/redeem.php`.
`tla routes slots` shows those with that text, `--all` those that only read, and `--json` prints data.

## 2. A scenario for one

```console
$ tla new 'POST /slots/{id}/take'
Wrote scenarios/PostSlotsTakeScenario.php.

Sent once, with somebody logged in, it answers 201: {"taken":1}
It changed Slot, users.
```

```php
#[Scenario]
final class PostSlotsTakeScenario
{
    private int|string $slot;

    public function setUp(): void
    {
        $this->slot = Rows::add(Slot::class, ['capacity' => 1]); // also: taken
        Rows::add(User::class, ['email' => 'ana@example.com', 'points' => 10]); // also: password
    }

    /** Two of these run at the same time. */
    #[Process(times: 2)]
    public function sendPost(App $app): void
    {
        $app->as('ana@example.com')->post("/slots/{$this->slot}/take");
    }
}
```

It fills in the rows, the path, the fields that the validation or the code asks for, who is logged in when the route wants somebody, and an answer for other servers. Then it sends the
request once, and says what came back. **Read that line.** The scenario is only worth running when the request does what it is for:

| It answers | Then |
| --- | --- |
| 2xx, and it changed tables | Go on |
| 2xx, and it changed no table | The rows or fields are not those of a request that does something |
| 401, 403, or a redirect to the login | `$app->as(...)`, or a user with the right role. For a webhook: its signature |
| 404 | A row is missing |
| 400, 422 | Correct the fields |
| 409 | The rows do not let it: nothing in stock, for example, or a date that is over. It is 2026-01-01 when a scenario starts |
| 500 | The reason is there. Often a row or a relation is missing |

## 3. Run it

There is no rule in the scenario, and none is needed: two requests at once must end [as if one came after the other](scenarios.md#without-a-rule). The report shows the steps of an order where they do not.

A report that begins with `WARNING: ... answered 409 every time` has checked nothing: go back to the table.

A rule of your own says more, since it also finds what is wrong for one request alone:

```php
#[AtEnd]
public function isNotOverbooked(): bool
{
    return Model::rows('Slot')[0]['taken'] <= Model::rows('Slot')[0]['capacity'];
}
```

Try the other half of the story as well: a second `#[Process]` method with the request that cancels, refunds or edits the same row.

## What App can do

| Call | Meaning |
| --- | --- |
| `$app->get($uri)`, `post($uri, $body)`, `put`, `patch`, `delete` | A request. An array is sent as JSON |
| `$app->submit($uri, $fields)` | A form, as a browser sends it, with its CSRF token |
| `$app->request($method, $uri, $body, $headers)` | Any other method |
| `$app->as($user)` | Somebody who is logged in. Laravel: the id or the model. Symfony: what the user provider finds the user by, such as the e-mail. Without a framework: what is in the session, `['user_id' => 1]` |
| `$app->with(['X-Key' => '...'])` | Headers for every request |
| `$app->command('orders:expire', ['--force' => true])` | A command of the console, such as one from cron. Without a framework it is a file: `$app->command('bin/expire.php')`. It gives an `Output`: `text` is what it wrote, to `STDOUT` too, `code` is its exit code, and `isOk()` says whether that is 0 |
| `$app->http(fn ($method, $url) => [...])` | What other servers answer, in `boot()`. An array is JSON, an `Answer` has a status |
| `$app->service(Checkout::class)` | A service from the container of the application |

An `Answer` has `status`, `body`, `json()` and `header('location')`. A process may send several requests, and each is a new process for PHP. `as()` gives a copy: it is another browser, with its own cookies.

A webhook is a request with the header that its sender signs:

```php
$body = ['type' => 'payment.succeeded', 'data' => ['reference' => 'ref-1']];
$app->with(['X-Signature' => hash_hmac('sha256', json_encode($body), config('services.pay.secret'))])->post('/webhooks/pay', $body);
```

Two of the same webhook, or a webhook and the page that the customer comes back to, are scenarios worth having.

## Where the tables come from

| Application | Tables |
| --- | --- |
| Laravel | The migrations, and the dump in `database/schema` |
| Symfony | The mapping of Doctrine |
| CodeIgniter, CakePHP, Yii 2 | The migrations, which the console of the framework runs |
| Others | A `.sql` file of the project with `CREATE TABLE`. `tla new` finds it, and writes `Model::schema('schema.sql')` into `setUp()` |

`mysqldump --no-data` and `pg_dump -s` give you such a file, and `Model::schema()` also replaces empty tables that a migration made.

**When the migrations do not tell everything:**

- **One fails.** The others still run, and a `WARNING` in the report names it and says why. Do not trust "No error found" before you have looked at it: a missing unique key hides or invents errors.
- **A trigger, a view, a check or a generated column** is not modelled, and a note names each.
- **Your database is not what the migrations say**, because somebody changed it by hand, or because an index is only made when there is data. TLA-PHP cannot see that: it never connects to your database.
  Give it a dump of the real tables with `Model::schema()` when that matters.
- **In Symfony, a migration has more than the mapping.** The tables come from the mapping, so a unique index that somebody wrote into a migration by hand is not there: a `WARNING` names it, and a note names each trigger.
- **A unique index of a part of the rows** (`CREATE UNIQUE INDEX ... WHERE ...`, or `options: ['where' => ...]` in the mapping) is not modelled, and a note says so: rows that it refuses are accepted.

## What to know

- **Sessions in the database** of Laravel are read and written together with the step before: only one browser has each of them.
- **A lock that asks again and again**, as `block()` does with the cache in the database, asks when something has changed, or when nobody else can go on. That it gives up because the others are slow is not tried.
- **It has more steps** than a call to one service: users and caches are read too. Two requests are usually done in seconds. When it takes too long, call [the service](scenarios.md) that has the race.
- **The first run of a large application is slow**, up to a few minutes, because its container, routes and mapping are read. That is kept in `~/.cache/tla-php`, and the runs after it start in seconds. In Symfony,
  warm the cache first: `APP_ENV=prod APP_DEBUG=0 php bin/console cache:warmup`. `tla doctor` says which container there is. That of `dev` works too, with more steps.
- **`#[Bind]`** reaches the services of Laravel and Symfony, and is refused elsewhere: [what it can do for requests](scenarios.md#for-requests).
- **Laravel, Symfony with API Platform, CodeIgniter, CakePHP, Laminas, Mezzio, Slim, Yii 2, Yii 3 and plain PHP** were compared with the real application on PHP and MySQL: [how far to trust it](accuracy.md).
- **Rate limiters** let requests through as they do in production. How often somebody came is not compared between orders.
- **Files** that the application writes are seen by all processes, and so is a cache that is a `.php` file for `include`. What only the framework writes for itself belongs to each process: logs,
  compiled templates and containers, `var/cache` of Symfony, and temporary files outside of the project. So a cache in a file that is old, or that two write at once, is found.
- **Uploads** in a form (`$_FILES`) cannot be sent yet.
