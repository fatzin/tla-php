# Laravel

This page is about calling a class of the application, with stand-ins for Laravel. To send requests to the whole application, with its real `vendor/`, see [Checking a route](../routes.md).

The model follows Laravel 13. Older versions work as far as their methods are the same. Tables come from `database/migrations`, settings from `config/*.php` and `.env`, routes and bindings from the service providers in
`app/Providers`. Laravel itself does not have to be installed.

## A controller, a user, and another system

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\{Auth, Cache, Http};
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;
use TlaPhp\Php\Rows;

final class Customer extends Authenticatable
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Booking extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class PayRequest extends FormRequest
{
    public function rules(): array
    {
        return ['card' => 'required|string'];
    }
}

final class PayController
{
    public function __invoke(PayRequest $request, Booking $booking)
    {
        abort_if($booking->customer_id !== $request->user()->id, 403);
        if ($booking->paid) {
            return response()->json(['error' => 'It is paid'], 409);
        }
        Http::post('https://pay.example.com/charges', ['card' => $request->validated('card'), 'amount' => $booking->price])->throw();
        $booking->update(['paid' => true]);

        return response()->json($booking);
    }
}

#[Scenario]
final class PayScenario
{
    /** Runs at the start of every process. */
    public function boot(): void
    {
        Http::fake(function ($request) {
            Model::record('charges', $request['amount']);

            return Http::response(['id' => 'ch_1']);
        });
    }

    public function setUp(): void
    {
        Model::table('customers', ['id' => 'integer', 'name' => 'string']);
        Model::table('bookings', ['id' => 'integer', 'customer_id' => 'integer', 'price' => 'integer', 'paid' => 'bool']);
        Rows::add(Customer::class);
        Rows::add(Booking::class, ['customer_id' => 1, 'price' => 90]);
    }

    /** A double click. */
    #[Process(times: 2)]
    public function pay(PayController $controller): void
    {
        Auth::login(Customer::findOrFail(1));
        $controller(PayRequest::create('/', 'POST', ['card' => 'tok_1']), Booking::findOrFail(1));
    }

    #[Invariant]
    public function isChargedOnce(): bool
    {
        return count(Model::recorded('charges')) <= 1;
    }
}
```

In an application with migrations, leave out the lines with `Model::table()`.

A lock around the call is one way to fix it. It should last longer than the request to the provider may take, and a key that makes the provider ignore a repeated charge
is still needed for the day when the server stops half-way:

<!-- tla: exit 0; replaces PayController::__invoke -->
```php
public function __invoke(PayRequest $request, Booking $booking)
{
    abort_if($booking->customer_id !== $request->user()->id, 403);

    return Cache::lock("pay:{$booking->id}", 60)->block(5, function () use ($request, $booking) {
        if ($booking->refresh()->paid) {
            return response()->json(['error' => 'It is paid'], 409);
        }
        Http::timeout(20)->withHeaders(['Idempotency-Key' => "booking-{$booking->id}"])
            ->post('https://pay.example.com/charges', ['card' => $request->validated('card'), 'amount' => $booking->price])->throw();
        $booking->update(['paid' => true]);

        return response()->json($booking);
    });
}
```

## What is modelled

- **Eloquent**: relations, scopes, casts, events and observers, `firstOrCreate()`, `createOrFirst()`, `updateOrCreate()`, `upsert()`, `increment()`, `lockForUpdate()`, `$touches`, soft deletes, UUIDs;
- **the query builder** and `DB::transaction()` with its attempts, nested transactions, `DB::afterCommit()`;
- **jobs**: retries, backoff, `failed()`, `ShouldBeUnique`, `WithoutOverlapping` and other middleware, chains, `afterCommit()`, `retry_after`, queued listeners, mails and notifications;
- **cache and locks**: `Cache::remember()`, `add()`, `increment()`, tags, `Cache::lock()`, `RateLimiter`, `Redis` with single values;
- **requests**: form requests with their rules, `Auth` with `attempt()`, gates and policies, JSON resources, `abort()`;
- **commands**: `Artisan::call(CloseDay::class, ['--days' => 3])`, by class, name or text, with arguments and options, `Isolatable` with its lock, and `Artisan::queue()`;
- **pages**: `session()` with flash data and old input, `redirect()`, `back()->withErrors()`, `view()`, `route()`, `url()`, cookies, `encrypt()`;
- **uploads**: `$request->file()`, `UploadedFile::fake()`, `store()`, `storeAs()`, and the rules `file`, `image`, `mimes`, `extensions` and sizes;
- `Http::fake()` with sequences, headers and connection errors, events and subscribers, `config()`, and the container with `extend()`, tags and contextual bindings;
- **factories** and seeders, batches and chains, `Storage`, `Sleep`, `Carbon`.

[Queues, locks and caches](../queues-locks-caches.md) says how the stores and queues differ from one another.

## Good to know

- **The queue** of `config/queue.php` and `.env` decides when a job shows up: with `database` it appears at the commit, with `redis` at once.
- **`update()` answers true** also when another request was faster. `Model::whereKey($id)->where('state', 'open')->update([...])` answers how many rows it changed: compare it with 1.
- **`$model->save()` writes the values that changed**, computed from what was read before. Two requests that add to a column lose one of the two: use `increment()`.
- **`firstOrCreate()`** needs a unique key in the database.
- **`Cache::lock(...)->get()` without `release()`** lasts until it runs out.
- **Mail and notifications** are left out, with a note. `Model::record()` in a listener counts them.

## Commands of the scheduler

A command that cron starts runs at the same time as the requests, and as itself, when the last run took too long. Start it in a process of its own:

```php
#[Process]
public function closeDay(): void
{
    Artisan::call(CloseDay::class, ['--days' => 1]);
}
```

`withoutOverlapping()` and `onOneServer()` belong to the schedule, which is not read: they keep two runs of the command apart, and not the command and a request. Questions get their default
answer, as with `--no-interaction`.

## Factories, batches, Redis and files

- **`fake()`** makes up its values. They are the same in every run, and different in every call and process, with `unique()` as well. When a value matters, say it: `state(['stock' => 1])`.
- **Batches** live in the table `job_batches`. Their callbacks and jobs that are closures are found in their files again by the worker. A job that fails in a batch or a chain runs its
  own `failed()` first, and then the callbacks.
- **A command of Redis** on a hash, list, set or sorted set is one step. `transaction()` is one step, and `pipeline()` one for each command. The members of a set come in the order in which they
  were added, which Redis does not promise.
- **Files of `Storage`** are shared by all processes. Each call is one step, and `append()` is three, as in Laravel.

## Pages, sessions and uploads

- **Each process has its own session**, which begins empty. Fill it in the process, before the controller is called. Two tabs of one user share a session on a real server, and Laravel
  writes it at the end of the request without a lock: do not rely on it for "only once".
- **`view()`** gives an object with a name and its data. No template runs, so queries that a template makes are not seen.
- **`route()`** makes an address of the name and the parameters, since no routes are read: `route('orders.show', 5)` is `http://localhost/orders/show/5`.
- **`Request::create()`** in a process is also what `request()` answers there. Give the files as the fifth argument.
- **An uploaded file** is a name, a type and a size, and its content is a text. `store()` writes it with `Storage`: two files of one name lose one of the two.
- **`Auth::attempt()`** looks for `App\Models\User`, or for `auth.providers.users.model` of the configuration.

Two uploads at the same time leave a file that nobody uses. Both read the old picture before either of them writes the new one:

<!-- tla: exit 12 -->
```php
<?php

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

final class Member extends \Illuminate\Foundation\Auth\User
{
    protected $guarded = [];
    public $timestamps = false;
}

final class AvatarController
{
    public function store(Request $request)
    {
        $request->validate(['photo' => 'required|image|max:2048']);
        $old = $request->user()->avatar;
        $request->user()->update(['avatar' => $request->file('photo')->store('avatars')]);
        if ($old !== null) {
            Storage::delete($old);
        }

        return back()->with('status', 'Saved');
    }
}

#[Scenario]
final class AvatarScenario
{
    public function setUp(): void
    {
        Model::table('members', ['avatar' => '?string']);
        Member::create();
    }

    #[Process(times: 2)]
    public function upload(AvatarController $controller): void
    {
        Auth::login(Member::findOrFail(1));
        $controller->store(Request::create('/avatar', 'POST', files: ['photo' => UploadedFile::fake()->image('me.jpg')]));
    }

    #[AtEnd]
    public function noFileIsLeftOver(): bool
    {
        return count(Storage::allFiles('avatars')) === 1;
    }
}
```

## What is refused

`active_url`, `dimensions`, e-mail addresses with quotes, brackets or comments; the blocking pops, `watch()` and `scan()` of Redis, scripts of your own, and a second connection to it;
paths and streams in `Storage`; the facade `Process`; commands of `routes/console.php`, of Laravel itself and of packages; a batch inside of a chain, and a closure in a queue
that uses a variable by reference; languages other than English in Carbon; a slug or `Str::ascii()` of other letters than Latin ones. Named queues get a note, since the model has one queue. The rule `email:dns` and
`Password::uncompromised()` ask the network: they pass here, with a note.

Examples: [laravel](../../tests/fixtures/scenarios/laravel) and a whole shop, [laravel-shop](../../tests/fixtures/scenarios/laravel-shop).
