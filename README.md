# TLA-PHP

Finds the order that breaks your PHP. You write down what must always be true, TLA-PHP tries every order, and shows the steps that break it.

- **In one class**: every public method, at any time, with any of its arguments. A coupon that stays in an empty cart needs only one user.
- **In an application**: two requests at the same time, a job that runs twice, or a server that stops half-way.

Errors, values outside a PHPDoc type, and requests that get in each other's way are found [without any rule](docs/scenarios.md#without-a-rule).

What you can rely on:

- **No database, no server.** Your code is parsed and interpreted, never executed. The database, queue, cache and clock are models of the real ones.
- **For the applications people write**: Laravel, Symfony with Doctrine, CodeIgniter, CakePHP, Yii, Laminas, Slim and plain PDO, with MySQL or PostgreSQL.
- **Not a sample, but all orders.** A test that passes a hundred times says little about a race. "No error found" here means that no order of these processes breaks the rule.
- **Measured against PHP itself.** The interpreter passes 96.2 % of the 13,006 official tests that PHP 8.5.13 passes on the same machine: [how that was counted, and what still differs](docs/accuracy.md#php-itself).

Underneath is TLA+: TLA-PHP also contains [its model checker](docs/tla-plus.md) and [its prover](docs/proofs.md), written in PHP.

> **Status: early development.** Read [how far to trust it](docs/accuracy.md) before you rely on a result.

## Install

Needs PHP 8.3 or later with `bcmath`.

```bash
composer require --dev tla-php/tla
```

## Use it

```bash
vendor/bin/tla doctor
```

says whether your application can be checked, and which methods to look at first. The quickest way in is a request:

```bash
vendor/bin/tla routes
vendor/bin/tla new 'POST /orders'
```

In Laravel there is a way without writing anything: `vendor/bin/tla tests` reads the feature tests that you have, and sends each request that changes something
[twice at the same time](docs/routes.md#from-the-tests-you-have).

`tla routes` asks the application's own router, and `tla new` writes a scenario that sends the request twice at the same time, through routes, middleware, login, controllers and listeners. No rule is
needed: [two at once must end as if one came after the other](docs/routes.md). For a method alone, which is quicker to run and to read,

```bash
vendor/bin/tla new 'App\Services\OrderService::place'
```

writes a scenario. You fill in the rows that matter and what must be true:

```php
#[Scenario]
class PlaceOrderScenario
{
    public function setUp(): void
    {
        Product::create(['name' => 'Lamp', 'stock' => 1, 'price' => 50]);
    }

    #[Process(times: 2)]
    public function buy(OrderService $orders): void
    {
        $orders->place(1, 1);
    }

    #[Invariant]
    public function stockIsNeverNegative(): bool
    {
        return Product::where('stock', '<', 0)->doesntExist();
    }
}
```

```console
$ vendor/bin/tla php scenarios/PlaceOrderScenario.php
Invariant violated: PlaceOrderScenario::stockIsNeverNegative()

  1. buy #1: select * from products where products.id = 1 limit 1 -> id 1, name 'Lamp', stock 1, price 50
       at app/Services/OrderService.php:19
  2. buy #1: update products set stock = stock - 1 where id = 1 -> 1 row
       at app/Services/OrderService.php:25
  3. buy #1: insert into orders (quantity, product_id) values (1, 1) -> id 1
       at app/Services/OrderService.php:27
  4. buy #2: select * from products where products.id = 1 limit 1 -> id 1, name 'Lamp', stock 1, price 50
       at app/Services/OrderService.php:19
  5. buy #1: commit -> ends
       products 1: stock 1 -> 0
  6. buy #2: update products set stock = stock - 1 where id = 1 -> 1 row
       at app/Services/OrderService.php:25
  7. buy #2: insert into orders (quantity, product_id) values (1, 1) -> id 2
       at app/Services/OrderService.php:27
  8. buy #2: commit -> ends
       products 1: stock 0 -> -1
```

The two requests read the stock before either of them wrote it, although both use a transaction. [Getting started](docs/getting-started.md) goes on from here to the fix.

## For coding agents

An agent can write the scenario, read the counterexample, and prove that its fix works:

```bash
vendor/bin/tla skill
```

installs a [skill](skills/tla-php/SKILL.md) into the project. [llms.txt](llms.txt) has everything on one page, and [the guide for agents](docs/agents.md) says how to work with it.

## Documentation

| | |
| --- | --- |
| [Getting started](docs/getting-started.md) | From the installation to the first fixed bug |
| [Checking a route](docs/routes.md) | Two requests to one route, through the whole application |
| [Common bugs](docs/common-bugs.md) | Fourteen patterns, each with a scenario that shows it and a fix |
| [Reading a counterexample](docs/reading-a-counterexample.md) | From the report to the line to change |
| [Scenarios](docs/scenarios.md) | Everything that a scenario can say |
| [The database](docs/database.md), [queues, locks and caches](docs/queues-locks-caches.md) | How the models behave |
| [Laravel](docs/frameworks/laravel.md), [Symfony](docs/frameworks/symfony.md), [CodeIgniter](docs/frameworks/codeigniter.md), [CakePHP](docs/frameworks/cakephp.md), [Yii](docs/frameworks/yii.md), [Laminas and Slim](docs/frameworks/laminas-slim.md), [plain PHP](docs/frameworks/plain-php.md) | An example, what is supported, and what to know |
| [Command line](docs/cli.md), [continuous integration](docs/ci.md), [troubleshooting](docs/troubleshooting.md) | Options, exit codes and messages |
| [Using it from PHP](docs/api.md) | A check from an editor, a bot or a test, with the report as an object |
| [Checking one class](docs/classes.md) | Invariants of a class, without a scenario |
| [Specifications](docs/tla-plus.md), [proofs](docs/proofs.md) | TLA+ itself: `tla check`, `tla eval`, `tla prove` |
| [How far to trust it](docs/accuracy.md) | What was compared with real databases and frameworks |

## Used on real code

[bug-hunt/](bug-hunt/README.md) holds what was found in Laravel and Symfony with TLA-PHP: the models, the scenarios, the traces and the lines of the
frameworks. The 21 findings listed there were then reproduced on the real frameworks, with scripts that anyone can run. Some were [known already](bug-hunt/README.md#known-upstream).
A later round, which began with reading the code, looked at [CakePHP, CodeIgniter, Laminas, Slim and Yii](bug-hunt/more-frameworks/README.md).
[Fourteen changes](bug-hunt/pull-requests/README.md), each with a test, are ready. Three were sent so far, to Symfony, Slim and Yii. [Symfony has merged the one we sent](https://github.com/symfony/symfony/pull/70047).

## Development

```bash
composer install
composer test
```

The examples in the documentation are tests as well. TLA-PHP follows TLC's semantics. When behavior is unclear, the reference is the source of
[tlaplus/tlaplus](https://github.com/tlaplus/tlaplus), not memory. [ROADMAP.md](ROADMAP.md) says what comes next.

## Acknowledgments

- [TLA-TS](https://github.com/aidenybai/tla-ts), which reimplemented TLC and TLAPM in TypeScript and inspired this project.
- [tla-py](https://github.com/theexperiencecompany/tla-py), which brought the same idea to Python. Running real code with stand-ins and changing places at shared
  operations, as `#[Scenario]` does, is an idea of both; no code was taken.
- [TLC and SANY](https://github.com/tlaplus/tlaplus) (MIT) and [TLAPM](https://github.com/tlaplus/tlapm) (BSD-2), the reference tools.

## License

MIT. The stand-ins of the frameworks and the modules of TLA+ have parts under the licenses of their authors: see [THIRD-PARTY.md](THIRD-PARTY.md).
