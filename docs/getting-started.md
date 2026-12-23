# Getting started

Two customers buy the last lamp at the same moment. Your tests are green, since a test runs one request after the other. TLA-PHP
runs both requests in every order of their SQL statements, and shows the order in which the stock ends at -1.

You need PHP 8.3 or later with `bcmath`. You do not need a database, a queue, or a running application: the code is read
and interpreted, not executed, and everything outside of it is simulated.

## 1. Install

TLA-PHP is not on Packagist yet. Clone it next to your project:

```bash
git clone https://github.com/fatzin/tla-php.git
composer install --working-dir=tla-php
```

and call `tla-php/bin/tla`, or add it to your project from there:

```bash
composer config repositories.tla-php path ../tla-php
composer require --dev tla-php/tla:@dev
```

which gives you `vendor/bin/tla`. The rest of this page writes `tla`.

## 2. Look at your project

In the directory with your `composer.json`:

```console
$ tla doctor
Project /home/you/shop
  Framework  Laravel 12.0
  Database   MySQL, as .env says
  Code       25 classes in app
  Tables     9: products, orders, coupons, authors, posts, tags, ...
  Scenarios  none yet

Where to look first (3 found, --all shows them). These are guesses from the text of the code, not errors that were found:

  1. App\Services\OrderService::place()
     app/Services/OrderService.php:16
     - decides by what it read (line 21) and then writes (->create(), line 27) without a lock: two at the same time may both pass
     tla new 'OrderService::place'
  ...
```

The first part says whether TLA-PHP understands the project: the framework, the database, and the tables from your migrations or
entities. If something is in the way, it says so here, and [troubleshooting](troubleshooting.md) helps.

The second part is a list of methods where the order of two processes may matter. It comes from reading the code, so a method in the list may
well be right, and one that is not there may be wrong. It is a place to start.

There are two ways to go on. **By route** is the quicker one, when the packages of the project are installed: `tla routes` lists what the application answers to, and
`tla new 'POST /orders'` writes a scenario that sends the request twice, through the middleware, the login and everything else. [Checking a route](routes.md) shows it.
**By method**, which the rest of this page does, has fewer steps, shorter reports, and needs nothing installed.

## 3. Write a scenario

```console
$ tla new 'OrderService::place'
Wrote scenarios/OrderServicePlaceScenario.php
```

```php
#[Scenario]
final class OrderServicePlaceScenario
{
    private int|string $product;

    /** The rows there are before anybody starts. A column that is not given gets a value that fits. */
    public function setUp(): void
    {
        $this->product = Rows::add(Product::class); // also: name, stock, price
        Rows::add(Order::class); // also: product_id, quantity, status, paid_at
    }

    /** Two of these run at the same time. */
    #[Process(times: 2)]
    public function place(OrderService $orderService): void
    {
        $orderService->place($this->product, 1);
    }

    /** What must be true when everybody has finished, in whatever order they ran. */
    #[AtEnd]
    public function holds(): bool
    {
        // It is false until you say what must hold, so that the first run shows the steps. For example:
        // return Product::where('stock', '<', 0)->doesntExist();
        return false;
    }
}
```

Two things are yours to say, since no tool can know them:

- **The situation.** One lamp in stock, not zero: `Rows::add(Product::class, ['stock' => 1])`. Races live at the limit: the last
  item, the last use of a coupon, a balance that is enough for one.
- **What must be true.** Here: the stock is never negative. Write it as a method that returns a `bool`.

So it becomes:

```php
public function setUp(): void
{
    $this->product = Rows::add(Product::class, ['stock' => 1]);
}

#[Invariant]
public function stockIsNeverNegative(): bool
{
    return Product::where('stock', '<', 0)->doesntExist();
}
```

`#[Invariant]` is checked after every step, and `#[AtEnd]` when everybody has finished.

## 4. Run it

```console
$ tla php scenarios/OrderServicePlaceScenario.php
Invariant violated: OrderServicePlaceScenario::stockIsNeverNegative()

  1. place #1: select * from products where products.id = 1 limit 1 -> id 1, name 'name', stock 1, price 0
       at app/Services/OrderService.php:19
  2. place #1: update products set stock = stock - 1, updated_at = '2026-01-01 00:00:00' where id = 1 -> 1 row
       at app/Services/OrderService.php:25
  3. place #1: insert into orders (quantity, product_id, ...) values (1, 1, ...) -> id 1
       at app/Services/OrderService.php:27
  4. place #2: select * from products where products.id = 1 limit 1 -> id 1, name 'name', stock 1, price 0
       at app/Services/OrderService.php:19
  5. place #1: commit -> ends
       products 1: stock 1 -> 0
  6. place #2: update products set stock = stock - 1, updated_at = '2026-01-01 00:00:00' where id = 1 -> 1 row
       at app/Services/OrderService.php:25
  ...
```

Read it from top to bottom: this is one real order of events. In step 4 the second request still sees a stock of 1, because the first one has not
committed. Both pass the `if`. [Reading a counterexample](reading-a-counterexample.md) says more.

## 5. Fix it, and run it again

The row has to be locked from the check to the commit:

```php
$product = Product::lockForUpdate()->findOrFail($productId);
```

```console
$ tla php scenarios/OrderServicePlaceScenario.php
No error found in Scenarios\OrderServicePlaceScenario.
  holds: OrderServicePlaceScenario::stockIsNeverNegative(), line 31

In one order or another, processes ended with these exceptions, which is not an error by itself:
  place #2: App\Services\OutOfStock: Only 0 left (app/Services/OrderService.php:22)
```

That covers every order of the steps of these two processes, not a sample of them. It says nothing about three processes, about a refund at the same
time, or about a worker that dies: those are other scenarios. Two options are worth a try on anything with money or a queue:

```bash
tla php scenarios/OrderServicePlaceScenario.php --crashes 1
tla php scenarios/OrderServicePlaceScenario.php --redeliveries 1
```

## 6. Keep it

Commit the scenario next to the code, and run the directory in [continuous integration](ci.md):

```bash
tla php scenarios
```

It answers in seconds, and the next person who removes the lock gets the counterexample.

## If you work with a coding agent

```bash
tla skill
```

installs a skill in `.claude/skills/tla-php`, so that the agent knows when to write a scenario and how to report what it finds.
Other agents can read [llms.txt](../llms.txt).

## Where to go next

- [Checking a route](routes.md) sends requests to the whole application.
- [Common bugs](common-bugs.md) has fourteen patterns to compare your code with.
- [Scenarios](scenarios.md) has everything a scenario can say: logged-in users, fakes for payment providers, time, webhooks.
- The page of [your framework](README.md) says what is modelled and what is not.
