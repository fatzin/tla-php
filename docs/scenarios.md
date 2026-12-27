# Scenarios

A scenario says who runs at the same time, what the rows are before that, and what must be true. `tla php` runs the application's own code in every
order of its steps, on a model of the database, the queue, the cache and the clock.

The application's code is not changed and not executed. TLA-PHP parses it and interprets it. There are two kinds of scenarios:

- **Requests**: a process takes `TlaPhp\Php\App` and sends requests, which go through the whole application, with the real code of its packages. [Checking a route](routes.md) is about these.
- **Services**: a process calls a class of the application. Framework classes are replaced by stand-ins from [stubs/](../stubs), so the framework does not have to be installed. This page is about these;
  processes, rules, rows, crashes and options are the same for both.

**To look for a bug in a package, a framework or an ORM, use `App`.** Only then does the code of `vendor/` run. A scenario without `App` has stand-ins in the place of the
framework: it can only find errors of the code that uses them, and "No error found" says nothing about the package itself. This one runs a command, with the real console, container and ORM:

```php
#[Scenario]
final class ImportTwice
{
    #[Process(times: 2)]
    public function import(App $app): void // TlaPhp\Php\App
    {
        $app->command('app:import', ['file' => 'orders.csv']);
    }

    #[AtEnd]
    public function everyOrderOnce(): bool
    {
        return count(Model::rows('orders')) === 1;
    }
}
```

`$app->service('doctrine')` and `$app->post('/orders')` reach the real code in the same way. The application needs its packages in `vendor/`, and Symfony its container
(`APP_ENV=prod php bin/console cache:clear`).

`tla new 'App\Service\Checkout::pay'` writes a first scenario for a method. This page explains its parts.

<!-- tla: exit 0 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use TlaPhp\Php\Attribute\{AtEnd, Bind, Invariant, Process, Scenario};
use TlaPhp\Php\Model;
use TlaPhp\Php\Rows;

final class Seat extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

interface Payments
{
    public function charge(int $amount): void;
}

final class Box
{
    public function __construct(private Payments $payments)
    {
    }

    public function sell(int $seatId, string $to): void
    {
        if (Seat::whereKey($seatId)->whereNull('taken_by')->update(['taken_by' => $to]) === 1) {
            $this->payments->charge(30);
        }
    }
}

final class FakePayments implements Payments
{
    public function charge(int $amount): void
    {
        Model::step("charges {$amount}");
        Model::record('charges', $amount);
    }
}

#[Scenario]
#[Bind(Payments::class, FakePayments::class)]
final class SellScenario
{
    private int $seat;

    /** Runs once, before everything, as one process. */
    public function setUp(): void
    {
        Model::table('seats', ['id' => 'integer', 'taken_by' => '?string']);
        $this->seat = Rows::add(Seat::class);
    }

    /** Two of these run at the same time. The parameters are services, from the container. */
    #[Process(times: 2)]
    public function sell(Box $box): void
    {
        $box->sell($this->seat, 'ana');
    }

    /** True after every step, on what is committed. */
    #[Invariant]
    public function isNeverPaidTwice(): bool
    {
        return count(Model::recorded('charges')) <= 1;
    }

    /** True when every process and every job has finished. */
    #[AtEnd]
    public function isSold(): bool
    {
        return Seat::findOrFail($this->seat)->taken_by === 'ana';
    }
}
```

Put scenarios in a directory of their own, such as `scenarios/`. They need no autoloading, and are no tests: keep them out of PHPUnit and out of static
analysis, which does not know the stand-ins.

## Processes

Every method with `#[Process]` is a request, a command or anything else that runs by itself. `times: 2` starts two. Different methods run at the same time as well.

- **Services** are parameters, filled by type as the framework does it. Each process has its own, as separate PHP processes have. A service that `setUp()`
  keeps in a property is an error for that reason.
- **Properties** that `setUp()` sets, such as the number of a row, are there for every process.
- **Jobs and messages** that a process sends are run by the workers of the scenario. `workers: 2` has two of them. For a job alone, dispatch it in `setUp()`: then no `#[Process]` is needed.
  With `crashes: 1` a process that dispatches is one that may die, and then the job was never sent.
- **An exception** ends its process, as it ends a request, and is no error by itself: "sold out" is an answer. The report lists them. An `Error`, such as
  a `TypeError`, is one, unless the method says `@throws` with its class.

Two processes find most races, and three the rest. Everything grows quickly with their number: start with two.

### The other half of the story

Think about who else touches the same rows: a refund during a purchase, the command from cron during a request, an admin who edits what
a customer buys. Two different methods are the scenarios that nobody has tried by hand.

## What must be true

| Attribute | Checked |
| --- | --- |
| `#[Invariant]` | After every step, on what is committed |
| `#[AtEnd]` | When every process has finished and the queues are empty |
| `#[Eventually]` | At some point of every run; with `after: 'other'`, whenever `other()` was true |

Such a method returns a `bool`. It may query the database, take services as parameters, and ask what was recorded.

- Say what must hold, not how: "the balance is the sum of the entries", "one charge for each order", "sold is at most the stock".
- Write one method for one rule. The report names the one that broke.
- Add one that says the work was done, such as "the order exists". Without it, code that always throws has no error either.
- An invariant sees every state in between, too. "Every paid order has an invoice" is false between two commits, so ask for it with `#[AtEnd]`.

`Model::record('name', $value)` writes into a log outside of the database, which no rollback undoes, and `Model::recorded('name')` reads it: what a bank, a mail server or a customer has seen.

## Without a rule

A scenario needs no rule of its own. When it has none, TLA-PHP checks one that fits nearly every request: **two at once must end as if one came after
the other**. It runs the processes in a queue, in every order of them, keeps how those end, and reports the first ending of an overlap that is not
among them:

```text
They got in each other's way: one after the other, in whatever order, they never end like this
  ...
One after the other, they end like this:
  - bookings: + id 1, slot_id 1
```

Compared are the rows, what was recorded, the jobs that are left or failed, and what is in the cache, in Redis and on the disks. The numbers of new
rows, random values and the moment make no difference. Whoever ended without having written anything, such as one that was refused, or gave up
waiting for a lock, may as well not have come.

- With `#[Invariant]`, `#[AtEnd]` or `#[Eventually]` it is only a warning in the notes, and `--serial` or `#[Scenario(serial: true)]` makes it an error. `serial: false` turns it off.
- An exception that only comes from overlapping, such as a duplicate key that the code had checked before, is in the notes. So is a request that then answers with a 500.
- **What is wrong for one request alone is not found**: an order that is charged twice because the customer sent it twice is the same in a queue. Neither is a wrong answer that
  leaves nothing behind. Write a rule for those.
- One process is one request. One that does the work of several, with `sleep()` between them, may well be interrupted there: give it a rule and `serial: false`.
- Processes that die and jobs that come twice do so in the queue as well, so this rule says nothing about them. Write one: "charged once".

## Rows

`setUp()` can use the models, factories of your own, or `Rows`, which fills in what you leave out:

```php
$customer = Rows::add(Customer::class, ['credits' => 10]);   // an entity or a model, by property or column
Rows::add('coupons', ['code' => 'WELCOME']);                 // or a table
Rows::addMany(3, Product::class, ['stock' => 1]);
```

A column that is not given gets its default, NULL when it may be, and else a value that fits its type. A foreign key that may not be NULL gets the first
row of its table, which is added when there is none. So add parents first, and name the relation when it matters:

```php
$order = Rows::add(Order::class, ['customer' => $customer, 'total' => 30]);
```

`Rows::add()` returns the number of the row. NULL in a column that your application always fills is the usual reason for
`Call to a member function ... on null`.

Give numbers that are close to the limit: one left in stock, a balance that is enough for one purchase.

## The start of a process

`boot()` runs at the start of every process: `Http::fake()` and bindings of services belong there. It also runs before `setUp()`, so it cannot use what `setUp()` sets.

Who is logged in belongs in the process itself:

```php
#[Process(times: 2)]
public function pay(CheckoutController $controller, Security $security, EntityManagerInterface $em): void
{
    $security->login($em->find(User::class, $this->user)); // Laravel: Auth::login(User::findOrFail($this->user))
    $controller->pay($this->order);
}
```

## Whatever is outside

A payment provider, a mail server or an SDK is given by the scenario. `#[Bind(Wanted::class, Given::class)]` says what to use for an interface, for a class,
for a parameter by name (`#[Bind('$currency', 'EUR')]`), or for a parameter of Symfony (`#[Bind('%shop.fee%', 5)]`). A fake for a class
has to extend it, so that types still fit:

```php
final class FakeStorage extends S3Storage
{
    public function __construct() {}

    public function upload(string $path, string $data): bool
    {
        return true;
    }
}
```

The class may be `final` or `readonly`: a fake of the scenario may extend it all the same, and remember things in properties.

### What to replace

`#[Bind]` is needed for what leaves the application, and useful for what costs steps and has nothing to do with the question. In a larger application, look for these before the first run,
in the class that you call, in what it calls, and in the listeners and handlers that it sets off:

- an SDK: storage in the cloud, payments, push messages, a search index;
- sockets, `curl_*()`, `exec()`, pictures and PDFs: bind the class of the application that uses them;
- the service that sends mail, when it renders templates or reads many tables;
- the audit log, statistics and notifications;
- a message or a job whose handler does a lot of work of its own. `Queue::fake()` or `Bus::fake()` in Laravel; [a bus that does nothing](frameworks/symfony.md#a-bus-that-does-nothing) in Symfony.

What cannot be built is reported when somebody uses it, and not before. A scenario that never gets there needs no fake.

### Trying a fix without touching the code

Bind a class that extends the one with the bug, and has the corrected method. The scenario stays as it is, so the two results can be compared:

```php
#[Bind(Wallet::class, LockedWallet::class)]
```

When it passes, make the change in the application and take the `#[Bind]` away: what you want to have checked is the code that runs.

### For requests

[Requests](routes.md) go through the application's own container, and `#[Bind]` reaches it as far as the container lets it:

- **Laravel**: an interface, a class, or a value of the configuration: `#[Bind('config.services.pay.key', 'test')]`.
- **Symfony**: a class for a service of your application. The container is compiled, and gives the fake what it has for the original. So leave the constructor out, or use the names of its parameters.
  `#[Bind('%env(NAME)%', 'value')]` works too.
- **Other applications**: call the service in the `#[Process]` method instead.

What cannot be done stops with a message. The notes of the report say `LockedWallet is used instead of App\Wallet, as #[Bind] says`: without that line, the result is not about the fix.
What another server answers is easier to say with `$app->http(...)` in `boot()`.

In a fake, these say what may happen:

| Call | Meaning |
| --- | --- |
| `Model::step('charges 30')` | A step of its own: others may run before it, and a process may die after it |
| `Model::call('charge 30', fn () => ..., new Timeout())` | Another system does what the closure says, and gives what it returns. With `failures: 1` the call may throw the exception: see [Calls that fail](#calls-that-fail) |
| `Model::choose(['paid', 'declined'])` | Any of these values. All are tried |
| `Model::mayThrow(new Timeout())` | Goes well or throws. Both are tried |
| `Model::record('charges', $id)` | What the other system remembers |
| `Model::passTime(30)` | It takes that long |

HTTP clients of the frameworks have their own fakes: `Http::fake()` in Laravel, `MockHttpClient` in Symfony, `MockHandler` of Guzzle.

A provider that takes the money and does not answer in time is worth trying: `--failures 1` does that to every call.

## Things that go wrong

| Option of `#[Scenario]` | Meaning |
| --- | --- |
| `crashes: 1` | One process may die between any two steps. Its transaction is rolled back, and the job of a dead worker is delivered again |
| `redeliveries: 1` | One job may be delivered twice |
| `failures: 1` | One call to another system fails: see [Calls that fail](#calls-that-fail) |
| `workers: 2` | Two workers take jobs at the same time |
| `delays: [90]` | 90 seconds may pass at any moment, for locks and keys that expire. Otherwise time only moves when nothing else can |
| `isolation: 'repeatable read'` | The isolation level: `read committed`, `repeatable read` or `serializable`. Without it, the default of the database: `repeatable read` for MySQL, `read committed` for PostgreSQL |
| `serial: true` | Every order has to end as if one process came after the other: see [Without a rule](#without-a-rule) |
| `database: 'postgres'` | `mysql` or `postgres`. Without it, what the project's configuration says |

On the command line, `--crashes`, `--redeliveries`, `--failures`, `--isolation`, `--serial` and `--database` replace those of the attribute, so one scenario answers several questions.

### Calls that fail

With `failures: 1` one call to another system fails, at any place and in one of two ways:

- **It never gets there**: the server cannot be reached, and nothing was done.
- **It gets there and is done, and the answer is lost**: the customer has paid, and your code sees a timeout. The two look the same to the code, so whoever tries again pays twice.

| What fails | What your code sees |
| --- | --- |
| Requests to `$app->http(...)`, through the clients of Laravel, Symfony and Guzzle, and `curl_exec()` | Their own exceptions, such as `ConnectionException` and `TransportException`, or `false` and `curl_errno()` |
| Mail of Laravel and Symfony, with the transports `smtp`, `sendmail` and `log` | The `TransportException` of the mailer |
| A job or message for a queue outside of the database | `RedisException` in Laravel, `TransportException` in Messenger |
| `Model::call()` in a fake of your own | The exception that you give it |

It takes a rule to find something, since a call can also fail when one process comes after the other:

```php
#[AtEnd]
public function isPaidOnce(): bool
{
    return count(Model::recorded('charges')) <= 1;
}
```

Redis, the cache and the database do not fail. A mail that Laravel gives to an API, such as that of Mailgun, is a request.

## What one step is

Processes only change places right before a step. Between two steps a process runs alone, which loses nothing, since the rest of its work is not
visible to the others. These are the steps:

- one SQL statement, a commit or a rollback;
- one operation on the cache, on Redis, or on a lock;
- putting a job in the queue, and taking one from it;
- `sleep()`, `Model::step()`, and the outcome of an external call.

`Model::record()`, `Model::rows()` and `Model::recorded()` are no steps: they are for the scenario to tell and to look, and nobody comes right before them. Where a process
decides something from `Model::rows()` or `Model::recorded()`, put a `Model::step()` before it. Better, let it read as the application does. The report says so when a process reads with one of them.

One statement is atomic, also when it changes many rows. A model event, a relation or `updateOrCreate()` is as many steps as the statements it sends.

## Larger applications

- **Call the smallest thing that has the race.** A controller works, but the service it calls has fewer steps, and needs less data.
- **`--max-states N`** ends the search after N states (200,000 unless you say so), and **`--max-seconds N`** after that time. "The search was cut short" is no "No error found".
  Prefer `--max-seconds` to `timeout`, which leaves you without a report.
- **Leave out what does not matter**: bind the class that writes the audit log or sends a push message to a fake that does nothing.
- **Listeners and subscribers run.** That is the point, and they need their rows and settings, too.
- **Several scenarios** are quicker as several commands at the same time: each uses one core.

## Money

Amounts with decimals are texts in the answers of the database, as PDO gives them. Count with `bcadd()` and the like, or with `BcMath\Number` of PHP 8.4, in the application and in the rules. A float would
make a rule fail for its last digit.

```php
#[AtEnd]
public function nothingIsLost(): bool
{
    $expected = new Number('19.99');
    foreach (Model::recorded('paid') as $paid) { // what was recorded as a Number is its text here
        $expected += $paid;
    }
    return new Number(Model::rows('accounts')[0]['balance']) == $expected;
}
```

Exact numbers do not keep two processes apart. In `tests/fixtures/scenarios/numbers/Interest.php` both read the balance before either writes it, and the interest of one is lost; with `FOR UPDATE` it is not.
A `Number` goes to SQL, a cache, a queue or `Model::record()` with its text, zeros included. With PHP 8.3 the class does not exist, and TLA-PHP says so.

## What is refused, and what is noted

A method, function, option or attribute that is not known is an error with its file and line, and exit code 255. TLA-PHP does not guess. Give a class for it
with `#[Bind]`, or move the call to a small class of your own.

What cannot change the result in a way the scenario would miss is left out and written under "Notes": routes and access attributes of controllers, statements of a
service provider's `boot()` that use something unknown, listeners whose classes cannot be read, mail that is sent. Read the notes: they are the assumptions of the result.

What a framework itself refuses, such as a `#[ORM\Version]` without a type, is an error of the application, with exit code 14. So is a class that repeats a property
of a trait in another way, such as `use Queueable;` with `public $afterCommit = true;`: PHP stops when it loads that class.

The environment is what `.env` says. `getenv()` and `$_ENV` read it, too, and files of the project can be read, but not written.

[Troubleshooting](troubleshooting.md) has the messages, and [How far to trust it](accuracy.md) what was compared with the real thing.
