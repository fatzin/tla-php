---
name: tla-php
description: Find and fix race conditions in PHP by checking every order of requests, jobs and crashes with TLA-PHP. Use when code reads something and then writes it (stock, balances, coupons, seats, limits, status changes), when a queue, webhook, cron command or retry may run something twice, when money or another system is involved, when someone reports "it sometimes happens twice" or a negative balance, and after changing a lock, a transaction or a unique key. Works with Laravel, Symfony and Doctrine, CodeIgniter, CakePHP, Yii, Laminas, Slim and plain PDO.
---

# Checking PHP for races with TLA-PHP

`tla php` runs the application's own code in every order of its SQL statements, commits, cache operations and jobs. It needs no database and no server. You write a
scenario: which requests run together, what the rows are, and what must be true. It answers with a counterexample or with "No error found".

The command is `vendor/bin/tla`, or `bin/tla` in a clone of TLA-PHP. `tla docs` lists the pages of the manual, and `tla docs common-bugs` prints one.

## When it is worth it

Yes: a check and then a write, a counter, "only once", "at most N", a job or webhook that may come twice or in the wrong order, a payment, two different actions on one row (a refund during
a shipment), a lock that somebody added or removed.

No: a pure function, a page that only reads, validation, layout. Write a normal test.

## The way to work

1. **Look around**, once for each project: `tla doctor`. It says whether the project can be checked, and which methods to look at. Its hints are guesses: read the code
   before you believe one, and look for others.
2. **Say the rule in one sentence** before you write anything: "a coupon is used at most `max_uses` times". If you cannot tell what the rule is from the code, its tests or
   the names of the columns, ask the user.
3. **Write the first scenario**. When the packages are installed (`vendor/`), start from the request, through the whole application: `tla routes`, then `tla new 'POST /orders/{id}/pay'`. It fills in
   rows, fields and the login, sends the request once, and says what it answered. Correct the rows and fields until it answers 2xx and changes the tables it should, and go to step 6.
   For a method alone, which has fewer steps: `tla new 'App\Service\Checkout::pay'`. It fills in the services, the rows and the fakes. Its `holds()` returns false on purpose.
4. **Run it once like that**: `tla php scenarios/CheckoutPayScenario.php`. Read the steps. Does the method get to its last write? If it stops early, the rows or the user are missing.
5. **Set the situation**: values at the limit (one in stock, a balance for one purchase), both processes at the same row.
6. **Run it without a property first**: then two at once must end as if one came after the other, which finds most races. After that **write the property**, which also
   finds what is wrong for one request alone, and run it again. A `WARNING` in the notes says that the queue would end otherwise: `--serial` shows how.
7. **If it finds something**, follow the steps in the code, and confirm that a real server could do the same. Then fix the code, never the scenario, and run it again.
8. **If it finds nothing**, prove that the scenario could: remove the lock or the condition for a moment and see it fail. Put it back.
9. **Try what else happens**: `--crashes 1` when there are two commits or another system, `--redeliveries 1` for jobs and webhooks, `--isolation repeatable-read` for MySQL.

## A scenario of requests

```php
#[Scenario]
final class PayScenario
{
    private int|string $order;

    public function setUp(): void
    {
        $this->order = Rows::add(Order::class, ['total' => 30, 'user_id' => Rows::add(User::class)]);
    }

    public function boot(App $app): void // what other servers answer, in every process
    {
        $app->http(fn (string $method, string $url) => ['id' => 'ch_1', 'status' => 'paid']);
    }

    #[Process(times: 2)]
    public function pay(App $app): void // TlaPhp\Php\App
    {
        $app->as(1)->post("/orders/{$this->order}/pay", ['method' => 'card']);
    }
}
```

- No rule is needed: two at once must end as if one came after the other. Add `#[AtEnd]` for "charged once", which also finds what one request does wrong.
- `$app->as()` takes the id in Laravel, the user identifier (often the e-mail) in Symfony, and the session (`['user_id' => 1]`) without a framework. `submit()` sends a form, `command()` runs a command, `with()` adds headers.
- `WARNING: ... answered 409 every time` means that nothing was checked. The line below it has the reason.
- `tla docs routes` has the rest.

## A scenario of services

```php
<?php

use TlaPhp\Php\Attribute\{AtEnd, Bind, Invariant, Process, Scenario};
use TlaPhp\Php\Model;
use TlaPhp\Php\Rows;

#[Scenario]
#[Bind(PaymentGateway::class, FakeGateway::class)]
final class CheckoutScenario
{
    private int|string $order;

    public function setUp(): void // once, before everything
    {
        $this->order = Rows::add(Order::class, ['total' => 30, 'customer_id' => Rows::add(Customer::class)]);
    }

    #[Process(times: 2)] // services are parameters; two of these run at the same time
    public function pay(Checkout $checkout): void
    {
        $checkout->pay($this->order);
    }

    #[Invariant] // after every step, on what is committed
    public function isChargedOnce(): bool
    {
        return count(Model::recorded('charges')) <= 1;
    }

    #[AtEnd] // when every process and every job has finished
    public function isPaid(): bool
    {
        return Model::rows('orders')[0]['paid'] === 1;
    }
}

final class FakeGateway extends PaymentGateway // may extend a final class, too
{
    public function __construct() {}

    public function charge(int $amount): string
    {
        Model::step("charges {$amount}");      // others may run before it
        Model::record('charges', $amount);     // no rollback undoes it
        Model::mayThrow(new \RuntimeException('Timeout')); // and the answer may get lost

        return 'ch_1';
    }
}
```

- `Rows::add(class or table, values)` fills in the rest and returns the id. Add parents first. NULL where the application always has a value ends in "on null".
- Log the user in inside of the process: `Auth::login(...)`, `$security->login(...)`. `Http::fake()` goes into `boot()`, which runs at the start of every process.
- A model that is an argument was read before the method began. Read it inside of the process, as a route does: `$service->cancel(Order::findOrFail($this->order))`.
- For a job alone, dispatch it in `setUp()` and write no `#[Process]`: a process that dispatches may die before it does, with `crashes: 1`.
- If the real system honours an idempotency key, the fake has to: `tla docs common-bugs` has one that does.
- Use two processes. Add a second `#[Process]` method for the other action, such as a refund.
- Keep it small: call the service that has the race, and bind what does not matter (mail, logs, push messages) to a fake that does nothing.
- An exception in a process is an answer, such as "sold out". An `Error` is a bug.
- Write a property about what was given away or charged, and not only about the counter: with a lost update the stock ends at 0, and two were sold.

## A class or a function without a database

No scenario is needed: put `#[Invariant]` on a method that returns bool, and `tla php File.php` calls the public methods in every order. `#[Always]` with a parameter
`self $before` compares the object before and after each call. `#[Range(0, 3)]` or `#[Values('a', 'b')]` gives a parameter its values; an `#[Invariant]` may have
parameters too, which suits functions that only compute. A file of functions works the same. `tla docs classes` has the rest.

## Exit codes

0 no error found · 12 the property is false · 13 `#[Eventually]` never happens, or a step breaks `#[Always]` or `#[Refines]` · 14 a PHP `Error`, often a missing row · 11 processes that wait for ever · 2 the search was cut short, and says
nothing · 255 something is not modelled: the message says what · 1 wrong command line · 150 syntax error. `--json` prints data. A pipe hides the exit code (`| head`): the first line of the
report says the same.

## When it stops with a message

- `X cannot be built here`, `X is an interface`: `#[Bind(X::class, Fake::class)]`.
- An SDK, a socket, storage, mail with templates, a handler with work of its own: replace them before the first run (`tla docs scenarios`, "What to replace").
- `... is not modelled`: bind a fake for the class of the application that calls it. Do not rewrite the code of the application only to please the tool.
- `Call to a member function ... on null`: give the relation in `Rows::add()`.
- `threw every time`, `answered 4xx every time`: the scenario checks nothing yet. Read the reason, and correct the rows.
- `The search was cut short`: `--max-seconds 300` ends with a report, `timeout` without one. Fewer processes, fewer rows, or a fake for listeners.

`tla docs troubleshooting` has the rest.

## Fixes, in the order to consider them

1. One statement that checks and writes: `UPDATE ... SET stock = stock - 1 WHERE id = ? AND stock > 0`, and look at the number of rows.
2. A unique key, and a handler for its exception. It is the only way for rows that do not exist yet.
3. A row lock from the first read to the commit: `lockForUpdate()`, `LockMode::PESSIMISTIC_WRITE`. Decide on the row that the lock gave you, and not on the object from before. Lock what all the processes share: the customer for a balance, not the product.
4. A version column, with a retry.
5. A lock in the cache, when it is not about a row. It has to be released after the commit, and it can run out.

You may not change the code? Bind a subclass with the corrected method, and run the same scenario.

A transaction alone fixes no check before a write. For another system: an idempotency key, and a row that says "started" before the call.

## What to tell the user

- What was checked: which actions, how many at a time, with crashes or not. "No error found" holds for these, and for nothing else.
- For a bug: the story in two or three sentences (who reads what, who writes when), the lines, what a customer would see, and the fix with the result of the run after it.
- Whether you saw it only in the model. It is a very good reason to believe it, and no observation of production.
- What you had to fake or leave out, and the notes of the report that matter.
- Never call code correct because a scenario passes that you did not see fail.
