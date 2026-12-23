<?php

namespace Behavior;

use App\Contracts\Gateway;
use App\Http\Requests\PlaceOrderRequest;
use App\Jobs\SyncCatalog;
use App\Models\Product;
use App\Models\Subscription;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What the rest of Laravel documents: cache, queue, HTTP client, validation, helpers. */
#[Scenario]
class Support
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    public function boot(): void
    {
        Http::fake([
            'api.example.com/ok' => Http::response(['id' => 7]),
            'api.example.com/*' => Http::response('no', 500),
        ]);
    }

    #[Process]
    public function library(Gateway $gateway): void
    {
        // Container and configuration
        $this->same('stripe k1', $gateway->name(), 'provider');
        $this->same(true, app(Gateway::class) === $gateway, 'singleton');
        $this->same(3, config('shop.limits.daily'), 'config');
        $this->same('none', config('shop.other', 'none'), 'config default');

        // Cache
        $this->same(null, Cache::get('a'), 'cache miss');
        $this->same('d', Cache::get('a', 'd'), 'cache default');
        Cache::put('a', ['x' => 1], 60);
        $this->same(['x' => 1], Cache::get('a'), 'cache hit');
        $this->same(false, Cache::add('a', 1), 'add');
        $calls = 0;
        $this->same(5, Cache::remember('b', now()->addMinute(), function () use (&$calls) { $calls++; return 5; }), 'remember');
        $this->same(5, Cache::remember('b', 60, function () use (&$calls) { $calls++; return 6; }), 'remembered');
        $this->same(1, $calls, 'called once');
        $this->same(6, Cache::increment('b'), 'increment');
        $this->same(6, cache()->pull('b'), 'pull');
        $this->same(false, Cache::has('b'), 'pulled');
        $lock = Cache::lock('l', 10);
        $this->same(true, $lock->get(), 'lock');
        $this->same(false, Cache::lock('l', 10)->get(), 'taken');
        $this->same(false, Cache::lock('l', 10)->release(), 'not mine');
        $this->same(true, $lock->release(), 'release');
        $this->same('in', Cache::lock('l')->get(fn () => 'in'), 'lock with a closure');
        $this->same(true, RateLimiter::attempt('k', 1, fn () => true), 'limiter');
        $this->same(false, RateLimiter::attempt('k', 1, fn () => true), 'limited');

        // HTTP client
        $this->same(7, Http::get('https://api.example.com/ok')->json('id'), 'json');
        $this->same(true, Http::post('https://api.example.com/bad')->serverError(), 'server error');
        $this->throws(RequestException::class, fn () => Http::retry(2)->get('https://api.example.com/bad'), 'retry throws');

        // Validation and requests
        $request = PlaceOrderRequest::create('/orders', 'POST', ['product_id' => 99, 'quantity' => 1]);
        $error = $this->throws(ValidationException::class, fn () => $request->validated(), 'exists');
        $this->same(['product_id'], array_keys($error->errors()), 'errors');
        Product::create(['name' => 'Lamp', 'stock' => 1, 'price' => 2]);
        $valid = Request::create('/', 'POST', ['name' => 'Desk', 'items' => [['id' => 1], ['id' => 1]], 'extra' => true])->validate([
            'name' => ['required', 'string', 'max:5', Rule::unique('products', 'name')],
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer|exists:products,id',
            'note' => 'nullable|string',
        ]);
        $this->same(['name' => 'Desk', 'items' => [['id' => 1], ['id' => 1]]], $valid, 'validated');
        $this->same(true, Validator::make(['n' => 'Lamp'], ['n' => Rule::unique('products', 'name')])->fails(), 'unique');
        $this->same(false, Validator::make(['n' => 'Lamp'], ['n' => Rule::unique('products', 'name')->ignore(1)])->fails(), 'unique but itself');
        $this->same(true, Validator::make(['n' => 5], ['n' => 'integer|between:6,9'])->fails(), 'between');

        // Observers, UUID keys, decimals
        $subscription = Subscription::create(['plan' => 'pro', 'price' => 9.9]);
        $this->same(true, Str::isUuid($subscription->id), 'uuid');
        $this->same('9.90', Subscription::find($subscription->id)->price, 'decimal');
        $this->same(['pro'], Model::recorded('observed'), 'observer');

        // Helpers
        $this->same('blog_post', Str::snake('BlogPost'), 'snake');
        $this->same('blogPost', Str::camel('blog_post'), 'camel');
        $this->same('a-b-c', Str::slug('A b_C!'), 'slug');
        $this->same('categories', Str::plural('category'), 'plural');
        $this->same([1, 2, 3], Arr::flatten([1, [2, [3]]]), 'flatten');
        $this->same(['a' => 1], Arr::only(['a' => 1, 'b' => 2], ['a']), 'only');
        $items = collect([['p' => 'x', 'n' => 2], ['p' => 'y', 'n' => 1], ['p' => 'x', 'n' => 3]]);
        $this->same(['x' => 5, 'y' => 1], $items->groupBy('p')->map(fn ($group) => $group->sum('n'))->all(), 'groupBy');
        $this->same([1, 2, 3], $items->sortBy('n')->pluck('n')->all(), 'sortBy');
        $this->same(['n' => 1, 'p' => 'y'], collect($items->firstWhere('p', 'y'))->sortKeys()->all(), 'firstWhere');
        [$big, $small] = $items->partition(fn ($item) => $item['n'] > 1);
        $this->same([2, 1], [$big->count(), $small->count()], 'partition');
        $this->same(2, data_get(['a' => ['b' => 2]], 'a.b'), 'data_get');
        $this->same(null, optional(null)->name, 'optional');
        $this->same(404, $this->throws(HttpException::class, fn () => abort_if(true, 404), 'abort')->getStatusCode(), 'status');
        $this->same('2026-01-31', Carbon::parse('2026-01-01')->endOfMonth()->toDateString(), 'Carbon');
        $this->same(true, Hash::check('secret', Hash::make('secret')), 'hash');
        $this->same(null, Auth::user(), 'guest');
        Log::info('done');

        // Events and jobs
        $heard = [];
        Event::listen('thing', function ($what) use (&$heard) { $heard[] = $what; });
        event('thing', ['yes']);
        $this->same(['yes'], $heard, 'event');
        SyncCatalog::dispatch('good');
        SyncCatalog::dispatch('good');
        dispatch(new SyncCatalog('bad'))->delay(60);
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1
            && Model::recorded('synced') === [['good', 1], ['good', 2], ['bad', 1], ['bad', 2]]
            && Model::recorded('failures') === ['catalog is broken']
            && Model::failed() === ['SyncCatalog'];
    }
}
