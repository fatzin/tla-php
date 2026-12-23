<?php

namespace Scenarios;

use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers/EloquentChecks.json.

#[Scenario]
final class EloquentCasts
{
    #[Process]
    public function run(): void
    {
        $invoice = Invoice::create(['status' => OrderStatus::Paid, 'amount' => 12.34, 'meta' => ['a' => 1], 'tags' => ['x', 'y'], 'settings' => ['k' => 'v'], 'paid_at' => '2026-01-01 10:00:00', 'rate' => '1.5']);
        $fresh = Invoice::find($invoice->id);
        $fresh->meta['b'] = 2;
        $fresh->tags->push('z');
        $fresh->save();
        $again = Invoice::find($invoice->id);
        $raw = DB::table('invoices')->first();
        H::answer([
            'enum' => [$fresh->status::class, $fresh->status->value, $fresh->status->label(), $raw->status],
            'enum from a string' => Invoice::create(['status' => 'shipped'])->status->name,
            'enum with a bad value' => H::t(fn () => Invoice::create(['status' => 'lost'])->status),
            'custom cast' => [$fresh->amount, $raw->amount, $invoice->amount],
            'set on the model' => (function () use ($fresh) { $fresh->amount = 0.1 + 0.2; return $fresh->getAttributes()['amount']; })(),
            'array object' => [$again->meta::class, $again->meta['a'], $again->meta['b'], $raw->meta],
            'collection' => [$again->tags::class, $again->tags->all()],
            'array' => $again->settings,
            'datetime' => [$again->paid_at::class, $again->paid_at->format('c')],
            'boolean and float' => [$again->is_open, $again->rate],
            'dirty after a change of an array object' => (function () use ($again) { $again->meta['c'] = 3; return [$again->isDirty('meta'), $again->isDirty('tags')]; })(),
            'casts as array' => array_keys($again->toArray()),
            'enum in to array' => $again->toArray()['status'],
            'enum comparison' => Invoice::where('status', OrderStatus::Paid)->count(),
        ]);
    }
}

#[Scenario]
final class EloquentLazyLoading
{
    #[Process]
    public function run(): void
    {
        $user = User::factory()->create();
        Order::factory()->count(2)->for($user)->create();
        $orders = Order::all();
        $before = H::t(fn () => $orders->first()->user->id);
        Eloquent::preventLazyLoading();
        $after = H::t(fn () => Order::all()->first()->user->id);
        $single = H::t(fn () => Order::first()->user->id);
        $eager = H::t(fn () => Order::with('user')->get()->first()->user->id);
        $loaded = H::t(function () { $all = Order::all(); $all->load('user'); return $all->first()->user->id; });
        $caught = [];
        Eloquent::handleLazyLoadingViolationUsing(function ($model, $relation) use (&$caught) { $caught[] = [$model::class, $relation]; });
        Order::all()->first()->user;
        $created = H::t(function () { return Order::factory()->create()->user->id !== null; });
        H::answer(['before' => $before, 'after' => $after, 'single' => $single, 'eager' => $eager, 'loaded' => $loaded, 'handler' => $caught, 'a model just created' => $created, 'prevents' => Eloquent::preventsLazyLoading()]);
    }
}

#[Scenario]
final class EloquentChunking
{
    #[Process]
    public function run(): void
    {
        Product::factory()->count(7)->create();
        $chunks = [];
        Product::chunkById(3, function ($products) use (&$chunks) { $chunks[] = $products->pluck('id')->all(); });
        $byId = [];
        Product::orderBy('id')->chunk(4, function ($products, $page) use (&$byId) { $byId[] = [$page, $products->count()]; });
        $stopped = [];
        Product::chunkById(2, function ($products) use (&$stopped) { $stopped[] = $products->count(); return count($stopped) < 2; });
        $lazy = [];
        foreach (Product::lazyById(3) as $product) { $lazy[] = $product->id; }
        $cursor = [];
        foreach (Product::cursor() as $product) { $cursor[] = $product->id; }
        $lazyOnce = Product::lazy(2)->map(fn ($product) => $product->id)->all();
        $updating = [];
        Product::chunkById(3, function ($products) use (&$updating) { foreach ($products as $product) { $product->update(['stock' => 100]); } $updating[] = $products->count(); });
        $each = 0;
        Product::orderBy('id')->each(function ($product) use (&$each) { $each += $product->id; }, 3);
        H::answer(['chunkById' => $chunks, 'chunk pages' => $byId, 'stop by returning false' => $stopped, 'lazyById' => $lazy, 'cursor' => $cursor, 'lazy' => $lazyOnce, 'update inside' => [$updating, Product::where('stock', 100)->count()], 'each' => $each, 'chunk of none' => (function () { $ran = 0; Tag::chunkById(2, function () use (&$ran) { $ran++; }); return $ran; })()]);
    }
}

#[Scenario]
final class EloquentRelationQueries
{
    #[Process]
    public function run(): void
    {
        $a = User::factory()->has(Order::factory()->count(2)->state(['total_cents' => 100]))->create();
        $b = User::factory()->has(Order::factory()->count(1)->state(['total_cents' => 500]))->create();
        $c = User::factory()->create();
        H::answer([
            'whereHas' => User::whereHas('orders')->pluck('id')->all(),
            'whereHas with a condition' => User::whereHas('orders', fn ($q) => $q->where('total_cents', '>', 200))->pluck('id')->all(),
            'whereDoesntHave' => User::whereDoesntHave('orders')->pluck('id')->all(),
            'has with a count' => User::has('orders', '>=', 2)->pluck('id')->all(),
            'withCount' => User::withCount('orders')->orderBy('id')->get()->map(fn ($u) => [$u->id, $u->orders_count])->all(),
            'withSum' => User::withSum('orders', 'total_cents')->orderBy('id')->get()->map(fn ($u) => [$u->id, $u->orders_sum_total_cents])->all(),
            'withMax and withAvg' => User::withMax('orders', 'total_cents')->orderBy('id')->get()->map(fn ($u) => $u->orders_max_total_cents)->all(),
            'withCount with a condition' => User::withCount(['orders as big' => fn ($q) => $q->where('total_cents', '>', 200)])->orderBy('id')->get()->map(fn ($u) => $u->big)->all(),
            'orWhereHas' => User::whereHas('orders', fn ($q) => $q->where('total_cents', 500))->orWhereDoesntHave('orders')->pluck('id')->all(),
            'whereRelation' => User::whereRelation('orders', 'total_cents', 500)->pluck('id')->all(),
            'loadCount' => $a->loadCount('orders')->orders_count,
            'loadSum' => $a->loadSum('orders', 'total_cents')->orders_sum_total_cents,
            'withExists' => User::withExists('orders')->orderBy('id')->get()->map(fn ($u) => $u->orders_exists)->all(),
            'has and with' => User::has('orders')->with('orders')->get()->map(fn ($u) => $u->orders->count())->all(),
        ]);
    }
}

#[Scenario]
final class EloquentLocks
{
    #[Process]
    public function run(): void
    {
        $user = User::factory()->has(Order::factory()->count(2))->create();
        $locked = DB::transaction(fn () => Order::where('user_id', $user->id)->lockForUpdate()->get()->count());
        $shared = DB::transaction(fn () => Order::where('user_id', $user->id)->sharedLock()->count());
        $withRelation = DB::transaction(function () use ($user) { $orders = Order::where('user_id', $user->id)->lockForUpdate()->with('user')->get(); return [$orders->count(), $orders->first()->user->id === $user->id]; });
        $viaRelation = DB::transaction(fn () => $user->orders()->lockForUpdate()->get()->count());
        $found = DB::transaction(fn () => Order::lockForUpdate()->find(1)?->id);
        $fresh = DB::transaction(fn () => Order::find(1)->fresh()?->id);
        $refresh = DB::transaction(function () { $order = Order::find(1); $order->refresh(); return $order->id; });
        $loaded = DB::transaction(function () use ($user) { $u = User::lockForUpdate()->find($user->id); return $u->orders()->count(); });
        H::answer(['lockForUpdate' => $locked, 'sharedLock' => $shared, 'with a relation' => $withRelation, 'through a relation' => $viaRelation, 'find' => $found, 'fresh' => $fresh, 'refresh' => $refresh, 'parent locked, children counted' => $loaded]);
    }
}

#[Scenario]
final class EloquentAfterCommit
{
    #[Process]
    public function run(): void
    {
        $log = [];
        DB::afterCommit(function () use (&$log) { $log[] = 'outside'; });
        DB::transaction(function () use (&$log) {
            DB::afterCommit(function () use (&$log) { $log[] = 'first'; });
            DB::transaction(function () use (&$log) { DB::afterCommit(function () use (&$log) { $log[] = 'nested'; }); });
            $log[] = 'body';
        });
        try {
            DB::transaction(function () use (&$log) { DB::afterCommit(function () use (&$log) { $log[] = 'never'; }); throw new \RuntimeException('x'); });
        } catch (\RuntimeException) {
            $log[] = 'rolled back';
        }
        DB::afterRollBack(function () use (&$log) { $log[] = 'rollback callback outside a transaction'; });
        H::answer(['log' => $log, 'level' => DB::transactionLevel()]);
    }
}
