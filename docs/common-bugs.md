# Bugs worth looking for, and how to fix them

Each section has a pattern, the smallest scenario that shows it, and a fix. Every example here is
complete: save it to a file and run `tla php file.php`. The tests of TLA-PHP run all of them, the broken
version and the fixed one, and check the exit code.

These are bugs of an application. To look for one **in a package, a framework or an ORM**, let the processes take `App $app` and use `$app->command(...)`, `$app->service(...)` or
`$app->post(...)`, which run the real code of `vendor/`. A scenario without `App`, as most of these are, has stand-ins for the framework, and can only find errors of the code that uses them:
see [Scenarios](scenarios.md).

| You see | Look at |
| --- | --- |
| An `if` on something that was read, then a write | [Check, then act](#check-then-act) |
| `$x->count++`, `$total = $total + ...` in PHP | [Lost updates](#lost-updates) |
| A lock on one row, a decision about another | [The wrong row is locked](#the-wrong-row-is-locked) |
| "At most N for each user" with a `count()` | [Limits that count rows](#limits-that-count-rows) |
| `exists()` or `findOneBy()`, then an insert | [Create it if it is not there](#create-it-if-it-is-not-there) |
| A webhook, or a job that a queue may deliver twice | [Delivered twice](#delivered-twice) |
| A webhook that sets a status, whatever it was | [Events in the wrong order](#events-in-the-wrong-order) |
| Two commits, or two `flush()`, in one request | [A crash in the middle](#a-crash-in-the-middle) |
| A call to a payment provider next to a write | [Another system and your database](#another-system-and-your-database) |
| `dispatch()` inside of a transaction | [A job that is too early](#a-job-that-is-too-early) |
| Two rows locked in one transaction | [Deadlocks](#deadlocks) |
| A command from cron that takes work from a table | [Two workers take the same row](#two-workers-take-the-same-row) |
| `Cache::lock()` around slow work | [A lock that ran out](#a-lock-that-ran-out) |
| `Cache::forget()` after a write | [An old value in the cache](#an-old-value-in-the-cache) |

## Check, then act

Two requests read the same row, both decide that there is room, and both write.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Coupon extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Coupons
{
    public function redeem(int $id): bool
    {
        $coupon = Coupon::findOrFail($id);
        if ($coupon->used >= $coupon->max_uses) {
            return false;
        }
        $coupon->increment('used');

        return true;
    }
}

#[Scenario]
final class CouponScenario
{
    public function setUp(): void
    {
        // An application with migrations does not need this line.
        Model::table('coupons', ['id' => 'integer', 'used' => 'integer', 'max_uses' => 'integer']);
        Coupon::create(['used' => 0, 'max_uses' => 1]);
    }

    #[Process(times: 2)]
    public function redeem(Coupons $coupons): void
    {
        if ($coupons->redeem(1)) {
            Model::record('discounts');
        }
    }

    #[AtEnd]
    public function isUsedOnce(): bool
    {
        return count(Model::recorded('discounts')) === 1;
    }
}
```

`DB::transaction()` alone does not help: under *read committed* and *repeatable read* a plain SELECT waits for nobody.
Lock the row before you read what you decide by:

<!-- tla: exit 0; replaces Coupons::redeem -->
```php
public function redeem(int $id): bool
{
    return DB::transaction(function () use ($id): bool {
        $coupon = Coupon::lockForUpdate()->findOrFail($id);
        if ($coupon->used >= $coupon->max_uses) {
            return false;
        }
        $coupon->increment('used');

        return true;
    });
}
```

Or let one statement check and write, and look at how many rows it changed:

<!-- tla: exit 0; replaces Coupons::redeem -->
```php
public function redeem(int $id): bool
{
    return Coupon::whereKey($id)->whereColumn('used', '<', 'max_uses')->increment('used') === 1;
}
```

In Doctrine, `$em->find(Coupon::class, $id, LockMode::PESSIMISTIC_WRITE)` inside of `wrapInTransaction()` does the same. An entity
that was loaded before keeps its old values with `$em->lock()`: lock it as you load it, or call `$em->refresh($coupon, LockMode::PESSIMISTIC_WRITE)`.
`#[ORM\Version]` works too, when somebody handles the `OptimisticLockException`.

## Lost updates

PHP reads a number, adds to it and writes the sum. What another request added in between is gone.

<!-- tla: exit 12 -->
```php
<?php

use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Accounts
{
    public function __construct(private PDO $pdo)
    {
    }

    public function deposit(int $id, int $amount): void
    {
        $select = $this->pdo->prepare('SELECT balance FROM accounts WHERE id = ?');
        $select->execute([$id]);
        $balance = (int) $select->fetchColumn();
        $this->pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$balance + $amount, $id]);
    }
}

#[Scenario]
final class DepositScenario
{
    public function setUp(): void
    {
        Model::table('accounts', ['id' => 'integer', 'balance' => 'integer']);
        Model::insert('accounts', ['balance' => 0]);
    }

    #[Process(times: 2)]
    public function deposit(Accounts $accounts): void
    {
        $accounts->deposit(1, 10);
    }

    #[AtEnd]
    public function hasBoth(): bool
    {
        return Model::rows('accounts')[0]['balance'] === 20;
    }
}
```

Let the database add:

<!-- tla: exit 0; replaces Accounts::deposit -->
```php
public function deposit(int $id, int $amount): void
{
    $this->pdo->prepare('UPDATE accounts SET balance = balance + ? WHERE id = ?')->execute([$amount, $id]);
}
```

In Laravel that is `increment()`. In Doctrine, changing a property and calling `flush()` is always the broken version, unless the entity was
loaded with a lock or has a version.

## The wrong row is locked

There is a lock, and still a race: the lock is on what is sold, and the decision is about who pays. Two purchases of different
products do not meet.

<!-- tla: exit 12 -->
```php
<?php

namespace App;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Rows;

#[ORM\Entity]
class Customer
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public int $credits = 0;
}

#[ORM\Entity]
class Product
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public int $stock = 0;
}

final class Purchase
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function buy(int $customerId, int $productId): void
    {
        $this->em->wrapInTransaction(function () use ($customerId, $productId): void {
            $product = $this->em->find(Product::class, $productId, LockMode::PESSIMISTIC_WRITE);
            $customer = $this->em->find(Customer::class, $customerId);
            if ($product->stock < 1 || $customer->credits < 10) {
                return;
            }
            $product->stock--;
            $this->em->createQuery('UPDATE App\Customer c SET c.credits = c.credits - 10 WHERE c.id = :id')->execute(['id' => $customerId]);
        });
    }
}

#[Scenario]
final class PurchaseScenario
{
    public function setUp(): void
    {
        Rows::add(Customer::class, ['credits' => 10]);
        Rows::addMany(2, Product::class, ['stock' => 5]);
    }

    /** Two tabs of the same customer, and two different products. */
    #[Process]
    public function first(Purchase $purchase): void
    {
        $purchase->buy(1, 1);
    }

    #[Process]
    public function second(Purchase $purchase): void
    {
        $purchase->buy(1, 2);
    }

    #[Invariant]
    public function creditsAreNeverNegative(EntityManagerInterface $em): bool
    {
        return $em->find(Customer::class, 1)->credits >= 0;
    }
}
```

Lock every row that the decision reads, always in the same order (see [deadlocks](#deadlocks)):

<!-- tla: exit 0; replaces Purchase::buy -->
```php
public function buy(int $customerId, int $productId): void
{
    $this->em->wrapInTransaction(function () use ($customerId, $productId): void {
        $customer = $this->em->find(Customer::class, $customerId, LockMode::PESSIMISTIC_WRITE);
        $product = $this->em->find(Product::class, $productId, LockMode::PESSIMISTIC_WRITE);
        if ($product->stock < 1 || $customer->credits < 10) {
            return;
        }
        $product->stock--;
        $customer->credits -= 10;
    });
}
```

A scenario that buys the same product twice never sees this. When a method takes several ids, write one process that shares each of them.

## Limits that count rows

There is no row to lock yet: both requests count 0 and both insert.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

final class Member extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Booking extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Bookings
{
    public function book(int $memberId, string $class): void
    {
        DB::transaction(function () use ($memberId, $class): void {
            if (Booking::where('member_id', $memberId)->count() >= 1) {
                throw new DomainException('One class a day');
            }
            Booking::create(['member_id' => $memberId, 'class' => $class]);
        });
    }
}

#[Scenario]
final class BookingScenario
{
    public function setUp(): void
    {
        Model::table('members', ['id' => 'integer']);
        Model::table('bookings', ['id' => 'integer', 'member_id' => 'integer', 'class' => 'string']);
        Member::create([]);
    }

    #[Process(times: 2)]
    public function book(Bookings $bookings): void
    {
        $bookings->book(1, 'yoga');
    }

    #[Invariant]
    public function isAtMostOne(): bool
    {
        return Booking::count() <= 1;
    }
}
```

Lock the row that all of them belong to:

<!-- tla: exit 0; replaces Bookings::book -->
```php
public function book(int $memberId, string $class): void
{
    DB::transaction(function () use ($memberId, $class): void {
        Member::lockForUpdate()->findOrFail($memberId);
        if (Booking::where('member_id', $memberId)->count() >= 1) {
            throw new DomainException('One class a day');
        }
        Booking::create(['member_id' => $memberId, 'class' => $class]);
    });
}
```

With *serializable* one of the two fails instead, and somebody has to try again. Under MySQL's *repeatable read* a
`lockForUpdate()` on the count makes the two a deadlock: safe, but one customer sees an error.

## Create it if it is not there

<!-- tla: exit 12 -->
```php
<?php

namespace App;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};

#[ORM\Entity]
class Subscriber
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public string $email = '';
}

final class Newsletter
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function join(string $email): void
    {
        $found = $this->em->getRepository(Subscriber::class)->findOneBy(['email' => $email]);
        if ($found !== null) {
            return;
        }
        $subscriber = new Subscriber();
        $subscriber->email = $email;
        $this->em->persist($subscriber);
        $this->em->flush();
    }
}

#[Scenario]
final class NewsletterScenario
{
    /** A double click. */
    #[Process(times: 2)]
    public function join(Newsletter $newsletter): void
    {
        $newsletter->join('ana@example.com');
    }

    #[AtEnd]
    public function isThereOnce(EntityManagerInterface $em): bool
    {
        return $em->getRepository(Subscriber::class)->count([]) === 1;
    }
}
```

Only a unique key prevents it: `#[ORM\Column(unique: true)]`, or `$table->unique('email')` in a migration. The one that loses then gets an
exception, which has to mean "already there" and not an error page:

```php
try {
    $this->em->flush();
} catch (UniqueConstraintViolationException) {
    // Somebody else was faster. The entity manager is closed now: do not use it again in this request.
}
```

`firstOrCreate()` of Laravel does this since version 10, and needs the unique key as well. Symfony's `UniqueEntity` and Laravel's
rule `unique` only read: they are for the message, not for the guarantee.

## Delivered twice

Queues and webhooks deliver *at least* once. `redeliveries: 1` delivers one job again; for a webhook, let two processes send the same event.
A job of Laravel needs `$tries` for that: without it a worker takes the second delivery as failed and does not run it, and the report warns of it.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Wallet extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Webhook
{
    /** @param array{id: string, wallet: int, amount: int} $event */
    public function handle(array $event): void
    {
        if (DB::table('events')->where('event_id', $event['id'])->exists()) {
            return;
        }
        Wallet::whereKey($event['wallet'])->increment('balance', $event['amount']);
        DB::table('events')->insert(['event_id' => $event['id']]);
    }
}

#[Scenario]
final class WebhookScenario
{
    public function setUp(): void
    {
        Model::table('wallets', ['id' => 'integer', 'balance' => 'integer']);
        Model::table('events', ['id' => 'integer', 'event_id' => 'string'], unique: [['event_id']]);
        Wallet::create(['balance' => 0]);
    }

    /** The provider did not get our answer in time, and sends the event again. */
    #[Process(times: 2)]
    public function deliver(Webhook $webhook): void
    {
        $webhook->handle(['id' => 'evt_1', 'wallet' => 1, 'amount' => 50]);
    }

    #[AtEnd]
    public function isCreditedOnce(): bool
    {
        return Wallet::find(1)->balance === 50;
    }
}
```

The unique key was there, but it was asked too late. Write the event first, and both in one transaction:

<!-- tla: exit 0; replaces Webhook::handle -->
```php
public function handle(array $event): void
{
    try {
        DB::transaction(function () use ($event): void {
            DB::table('events')->insert(['event_id' => $event['id']]);
            Wallet::whereKey($event['wallet'])->increment('balance', $event['amount']);
        });
    } catch (UniqueConstraintViolationException) {
        // It was handled already.
    }
}
```

## Events in the wrong order

A provider sends one event for each attempt, and does not promise their order. A customer whose first card was declined pays with a second one. When the first event is late, or is sent
again, the paid order is "failed". Handling each event only once does not help: these are two events.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Order extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class PaymentEvents
{
    public function succeeded(int $order): void
    {
        Order::findOrFail($order)->update(['status' => 'paid']);
    }

    public function failed(int $order): void
    {
        Order::findOrFail($order)->update(['status' => 'failed']);
    }
}

#[Scenario]
final class LateEvent
{
    public function setUp(): void
    {
        Model::table('orders', ['id' => 'int', 'status' => 'string']);
        Order::create(['status' => 'pending']);
    }

    /** The second card is accepted ... */
    #[Process]
    public function accepted(PaymentEvents $events): void
    {
        $events->succeeded(1);
    }

    /** ... and the news about the first one, which was declined, comes at any moment. */
    #[Process]
    public function declined(PaymentEvents $events): void
    {
        $events->failed(1);
    }

    #[AtEnd]
    public function whatIsPaidStaysPaid(): bool
    {
        return Order::findOrFail(1)->status === 'paid';
    }
}
```

The state says which changes are still possible, and one statement checks and writes:

<!-- tla: exit 0; replaces PaymentEvents::failed -->
```php
public function failed(int $order): void
{
    Order::whereKey($order)->where('status', 'pending')->update(['status' => 'failed']);
}
```

`if ($order->status === 'pending')` before the write is not enough, since the other event may be handled between the two: that is [check, then act](#check-then-act) again. Another way is to keep
the number of the attempt with the order, and to ignore events of any other.

## A crash in the middle

A deploy, the memory limit or a timeout can end a process between any two statements. `crashes: 1` tries every place.

<!-- tla: exit 12 -->
```php
<?php

use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Transfer
{
    public function __construct(private PDO $pdo)
    {
    }

    public function send(int $from, int $to, int $amount): void
    {
        $this->pdo->prepare('UPDATE accounts SET balance = balance - ? WHERE id = ?')->execute([$amount, $from]);
        $this->pdo->prepare('UPDATE accounts SET balance = balance + ? WHERE id = ?')->execute([$amount, $to]);
    }
}

#[Scenario(crashes: 1)]
final class TransferScenario
{
    public function setUp(): void
    {
        Model::table('accounts', ['id' => 'integer', 'balance' => 'integer']);
        Model::insert('accounts', ['balance' => 100]);
        Model::insert('accounts', ['balance' => 0]);
    }

    #[Process]
    public function send(Transfer $transfer): void
    {
        $transfer->send(1, 2, 30);
    }

    #[AtEnd]
    public function noMoneyIsLost(): bool
    {
        return array_sum(array_column(Model::rows('accounts'), 'balance')) === 100;
    }
}
```

<!-- tla: exit 0; replaces Transfer::send -->
```php
public function send(int $from, int $to, int $amount): void
{
    $this->pdo->beginTransaction();
    try {
        $this->pdo->prepare('UPDATE accounts SET balance = balance - ? WHERE id = ?')->execute([$amount, $from]);
        $this->pdo->prepare('UPDATE accounts SET balance = balance + ? WHERE id = ?')->execute([$amount, $to]);
        $this->pdo->commit();
    } catch (Throwable $error) {
        $this->pdo->rollBack();
        throw $error;
    }
}
```

Two calls of `$em->flush()` are two transactions, too. So are a service that commits and an event listener that writes after it. When the two cannot be
one transaction, let whoever runs next finish the work: ask what is missing, instead of "did I start this already?".

## Another system and your database

No transaction covers a payment provider. Say in a fake what the provider keeps, with `Model::record()`, and let a worker die or a job come twice.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Foundation\Queue\Queueable;
use TlaPhp\Php\Attribute\{AtEnd, Bind, Process, Scenario};
use TlaPhp\Php\Model;

final class Invoice extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

interface Payments
{
    public function charge(int $amount, string $key): void;
}

final class ChargeInvoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(private int $invoiceId)
    {
    }

    public function handle(Payments $payments): void
    {
        $invoice = Invoice::findOrFail($this->invoiceId);
        if ($invoice->paid) {
            return;
        }
        $payments->charge($invoice->total, bin2hex(random_bytes(8)));
        $invoice->update(['paid' => true]);
    }
}

/** A provider that charges once for each key, as real ones do. */
final class FakePayments implements Payments
{
    public function charge(int $amount, string $key): void
    {
        Model::step("charges {$amount}");
        if (!in_array($key, Model::recorded('charges'), true)) {
            Model::record('charges', $key);
        }
    }
}

#[Scenario(crashes: 1)]
#[Bind(Payments::class, FakePayments::class)]
final class InvoiceScenario
{
    public function setUp(): void
    {
        Model::table('invoices', ['id' => 'integer', 'total' => 'integer', 'paid' => 'bool']);
        Invoice::create(['total' => 90, 'paid' => false]);
    }

    #[Process]
    public function pay(): void
    {
        ChargeInvoice::dispatch(1);
    }

    #[AtEnd]
    public function isChargedOnce(): bool
    {
        return count(Model::recorded('charges')) <= 1;
    }
}
```

The worker died after the charge and before the update, so the job ran again with a new key. A key that names the thing that is paid is the same each time:

<!-- tla: exit 0; replaces ChargeInvoice::handle -->
```php
public function handle(Payments $payments): void
{
    $invoice = Invoice::findOrFail($this->invoiceId);
    if ($invoice->paid) {
        return;
    }
    $payments->charge($invoice->total, "invoice-{$invoice->id}");
    $invoice->update(['paid' => true]);
}
```

## A job that is too early

The queue does not wait for the transaction. A worker may take the job before the commit, and finds no row; or the transaction is
rolled back, and the job runs anyway.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Order extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class SendReceipt implements ShouldQueue
{
    use Queueable;

    public function __construct(private int $orderId)
    {
    }

    public function handle(): void
    {
        if (Order::find($this->orderId) !== null) {
            Model::record('receipts', $this->orderId);
        }
    }
}

final class Checkout
{
    public function place(): void
    {
        DB::transaction(function (): void {
            $order = Order::create(['state' => 'new']);
            SendReceipt::dispatch($order->id);
            $order->update(['state' => 'placed']);
        });
    }
}

#[Scenario]
final class ReceiptScenario
{
    public function setUp(): void
    {
        Model::table('orders', ['id' => 'integer', 'state' => 'string']);
    }

    #[Process]
    public function place(Checkout $checkout): void
    {
        $checkout->place();
    }

    #[AtEnd]
    public function everyOrderHasAReceipt(): bool
    {
        return count(Model::recorded('receipts')) === Order::count();
    }
}
```

<!-- tla: exit 0; replaces Checkout::place -->
```php
public function place(): void
{
    DB::transaction(function (): void {
        $order = Order::create(['state' => 'new']);
        SendReceipt::dispatch($order->id)->afterCommit();
        $order->update(['state' => 'placed']);
    });
}
```

`'after_commit' => true` in `config/queue.php` does it for all jobs. In Symfony, use the stamp `DispatchAfterCurrentBusStamp` inside of a handler
with the middleware `doctrine_transaction`, or dispatch after `wrapInTransaction()`. With a queue in the same database (`database`, `doctrine://`) the job
commits together with the rest, and there is nothing to fix: TLA-PHP reads the configuration and knows. With `afterCommit()`, a crash right after the
commit still loses the job. Where that matters, write the job to a table in the transaction (an outbox).

## Deadlocks

Two transfers in opposite directions each hold what the other one needs. The database ends one of them with an exception.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Account extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Transfers
{
    public function send(int $from, int $to, int $amount): void
    {
        DB::transaction(function () use ($from, $to, $amount): void {
            Account::lockForUpdate()->findOrFail($from)->decrement('balance', $amount);
            Account::lockForUpdate()->findOrFail($to)->increment('balance', $amount);
        });
    }
}

#[Scenario]
final class TransfersScenario
{
    public function setUp(): void
    {
        Model::table('accounts', ['id' => 'integer', 'balance' => 'integer']);
        Account::create(['balance' => 100]);
        Account::create(['balance' => 100]);
    }

    #[Process]
    public function there(Transfers $transfers): void
    {
        $transfers->send(1, 2, 10);
        Model::record('sent');
    }

    #[Process]
    public function back(Transfers $transfers): void
    {
        $transfers->send(2, 1, 10);
        Model::record('sent');
    }

    #[AtEnd]
    public function bothWentThrough(): bool
    {
        return count(Model::recorded('sent')) === 2;
    }
}
```

Take the locks in the same order everywhere:

<!-- tla: exit 0; replaces Transfers::send -->
```php
public function send(int $from, int $to, int $amount): void
{
    DB::transaction(function () use ($from, $to, $amount): void {
        $accounts = Account::lockForUpdate()->orderBy('id')->findMany([$from, $to])->keyBy('id');
        $accounts[$from]->decrement('balance', $amount);
        $accounts[$to]->increment('balance', $amount);
    });
}
```

`DB::transaction($callback, attempts: 3)` tries again after a deadlock, which is fine when the callback does nothing outside of the database.
A deadlock breaks no invariant by itself, so ask for the work with `#[AtEnd]`, as above.

## Two workers take the same row

A command from cron that is slower than its interval runs next to itself.

<!-- tla: exit 12 -->
```php
<?php

use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class SendMails
{
    public function __construct(private PDO $pdo)
    {
    }

    public function run(): void
    {
        foreach ($this->pdo->query("SELECT id FROM mails WHERE state = 'waiting'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            Model::record('sent', $id);
            $this->pdo->prepare("UPDATE mails SET state = 'sent' WHERE id = ?")->execute([$id]);
        }
    }
}

#[Scenario]
final class MailScenario
{
    public function setUp(): void
    {
        Model::table('mails', ['id' => 'integer', 'state' => 'string']);
        Model::insert('mails', ['state' => 'waiting']);
    }

    #[Process(times: 2)]
    public function cron(SendMails $command): void
    {
        $command->run();
    }

    #[AtEnd]
    public function isSentOnce(): bool
    {
        return count(Model::recorded('sent')) === 1;
    }
}
```

Take the row with one statement, and work on it only when that changed it:

<!-- tla: exit 0; replaces SendMails::run -->
```php
public function run(): void
{
    foreach ($this->pdo->query("SELECT id FROM mails WHERE state = 'waiting'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $take = $this->pdo->prepare("UPDATE mails SET state = 'sending' WHERE id = ? AND state = 'waiting'");
        $take->execute([$id]);
        if ($take->rowCount() !== 1) {
            continue;
        }
        Model::record('sent', $id);
        $this->pdo->prepare("UPDATE mails SET state = 'sent' WHERE id = ?")->execute([$id]);
    }
}
```

`SELECT ... FOR UPDATE SKIP LOCKED` in a transaction works as well, in MySQL 8 and PostgreSQL. `withoutOverlapping()` of Laravel's
scheduler and Symfony's `LockableTrait` keep the command from running twice, on one server or on all of them depending on their store.
Now try `crashes: 1`: a mail may stay in `sending` for ever, so something has to look for those.

## A lock that ran out

A lock with a time protects for that time only. `delays` lets seconds pass at any moment, as a slow request or a full disk does.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Support\Facades\Cache;
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

final class Import
{
    public function run(): void
    {
        $lock = Cache::lock('import', 60);
        if (!$lock->get()) {
            return;
        }
        Model::record('running', 1);
        Model::step('reads the file');
        Model::record('running', -1);
        $lock->release();
    }
}

#[Scenario(delays: [90])]
final class ImportScenario
{
    #[Process(times: 2)]
    public function import(Import $import): void
    {
        $import->run();
    }

    #[Invariant]
    public function onlyOneRuns(): bool
    {
        return array_sum(Model::recorded('running')) <= 1;
    }
}
```

There is no fix in the lock itself. Give it more time than the work can take and stop the work before that, or make a second run harmless: let the write
at the end check that nobody else was there, with a version or with the state it expects.

## An old value in the cache

One request reads the old row, another one writes it and forgets the key, and then the first puts the old value back, where it stays.

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\Cache;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Price extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Prices
{
    public function show(int $id): int
    {
        return (int) Cache::rememberForever("price.{$id}", fn () => Price::findOrFail($id)->amount);
    }

    public function change(int $id, int $amount): void
    {
        Price::whereKey($id)->update(['amount' => $amount]);
        Cache::forget("price.{$id}");
    }
}

#[Scenario]
final class PriceScenario
{
    public function setUp(): void
    {
        Model::table('prices', ['id' => 'integer', 'amount' => 'integer']);
        Price::create(['amount' => 10]);
    }

    #[Process]
    public function visit(Prices $prices): void
    {
        $prices->show(1);
    }

    #[Process]
    public function edit(Prices $prices): void
    {
        $prices->change(1, 20);
    }

    #[AtEnd]
    public function showsTheNewPrice(): bool
    {
        return (int) Cache::get('price.1', 20) === 20;
    }
}
```

A time to live is the usual answer: the value is wrong for a minute, and not for ever. Then say that in the property. Where even a minute is too
long, put a version of the row into the key, or read the row itself.
