<?php

namespace Scenarios;

use App\Subscribers\ArraySubscriber;
use App\Subscribers\OrderSubscriber;
use App\Support\LogTransport;
use App\Support\Mailer;
use App\Support\Reports;
use App\Support\Report;
use App\Support\SalesReport;
use App\Support\SmtpTransport;
use App\Support\StockReport;
use App\Support\Transport;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers/ContainerChecks.json.

#[Scenario]
final class ContainerExtend
{
    #[Process]
    public function run(): void
    {
        $app = app();
        $app->bind(Mailer::class, fn () => new Mailer(new SmtpTransport(), 'a@x.com'));
        $app->extend(Mailer::class, function (Mailer $mailer, $app) { $mailer->from = 'extended-' . $mailer->from; return $mailer; });
        $first = $app->make(Mailer::class)->from;
        $app->singleton('shared', fn () => new Mailer(new SmtpTransport(), 's'));
        $app->extend('shared', function (Mailer $mailer) { $mailer->from .= '+1'; return $mailer; });
        $a = $app->make('shared');
        $b = $app->make('shared');
        $app->extend('shared', function (Mailer $mailer) { $mailer->from .= '+2'; return $mailer; });
        H::answer(['bound closure' => $first, 'singleton' => [$a->from, $a === $b], 'after it was resolved' => $app->make('shared')->from, 'resolved is the same object' => $app->make('shared') === $a]);
    }
}

#[Scenario]
final class ContainerContextual
{
    #[Process]
    public function run(): void
    {
        $app = app();
        $app->bind(Transport::class, LogTransport::class);
        $app->when(Mailer::class)->needs(Transport::class)->give(SmtpTransport::class);
        $app->when(Mailer::class)->needs('$from')->give('contextual@x.com');
        $mailer = $app->make(Mailer::class);
        $app->when(Reports::class)->needs('$reports')->giveTagged('reports');
        $app->tag([SalesReport::class, StockReport::class], 'reports');
        $app->when('Scenarios\Other')->needs(Transport::class)->give(fn () => new LogTransport());
        H::answer([
            'plain' => $app->make(Transport::class)->name(),
            'contextual class' => $mailer->transport->name(),
            'contextual primitive' => $mailer->from,
            'giveTagged' => $app->make(Reports::class)->titles(),
            'a closure' => $app->make(Other::class)->transport->name(),
            'config' => (function () use ($app) { config(['shop.from' => 'cfg@x.com']); $app->when(Mailer::class)->needs('$from')->giveConfig('shop.from'); return $app->make(Mailer::class)->from; })(),
        ]);
    }
}

final class Other
{
    public function __construct(public Transport $transport) {}
}

#[Scenario]
final class ContainerTags
{
    #[Process]
    public function run(): void
    {
        $app = app();
        $app->tag([SalesReport::class, StockReport::class], 'reports');
        $app->tag(SalesReport::class, ['again', 'more']);
        $tagged = $app->tagged('reports');
        $titles = [];
        foreach ($tagged as $report) { $titles[] = $report->title(); }
        H::answer(['titles' => $titles, 'count' => count($tagged), 'a second tag' => array_map(fn ($r) => $r->title(), iterator_to_array($app->tagged('again'))), 'an unknown tag' => iterator_to_array($app->tagged('none')), 'is lazy' => $tagged instanceof \Traversable]);
    }
}

#[Scenario]
final class ContainerAliasesAndState
{
    #[Process]
    public function run(): void
    {
        $app = app();
        $app->alias(Mailer::class, 'mailer');
        $app->bind(Transport::class, SmtpTransport::class);
        $before = [$app->resolved(Mailer::class), $app->bound(Mailer::class), $app->isAlias('mailer'), $app->bound('mailer')];
        $viaAlias = $app->make('mailer');
        $after = [$app->resolved(Mailer::class), $app->resolved('mailer')];
        $log = [];
        $app->resolving(Mailer::class, function (Mailer $mailer) use (&$log) { $log[] = 'resolving'; });
        $app->afterResolving(Mailer::class, function (Mailer $mailer) use (&$log) { $log[] = 'after'; });
        $app->make(Mailer::class);
        $parameters = $app->make(Mailer::class, ['from' => 'param@x.com']);
        $app->singletonIf('once', fn () => 'first');
        $app->singletonIf('once', fn () => 'second');
        $app->bindIf('twice', fn () => 'first');
        $app->bindIf('twice', fn () => 'second');
        $app->instance('inst', 'value');
        $app->scoped('scoped', fn () => new \stdClass());
        H::answer([
            'before' => $before,
            'alias' => $viaAlias::class,
            'after' => $after,
            'callbacks' => $log,
            'parameters' => $parameters->from,
            'singletonIf' => $app->make('once'),
            'bindIf' => $app->make('twice'),
            'instance' => [$app->make('inst'), $app->isShared('inst')],
            'scoped is shared' => $app->make('scoped') === $app->make('scoped'),
            'singleton isShared' => (function () use ($app) { $app->singleton('s', fn () => 1); return [$app->isShared('s'), $app->isShared('twice')]; })(),
            'makeWith' => $app->makeWith(Mailer::class, ['from' => 'with@x.com'])->from,
            'call with parameters' => $app->call(fn (Mailer $mailer, string $extra = 'none') => [$mailer->from, $extra], ['extra' => 'given']),
            'call a method string' => $app->call(OrderSubscriber::class . '@onPlaced', ['event' => 1]),
            'forget' => (function () use ($app) { $app->instance('gone', 1); $app->forgetInstance('gone'); return $app->bound('gone'); })(),
        ]);
    }
}

#[Scenario]
final class GateHooks
{
    #[Process]
    public function run(): void
    {
        $user = new User(['name' => 'A']);
        $log = [];
        Gate::define('edit', fn ($user, $thing = null) => $thing === 'mine');
        Gate::before(function ($user, $ability) use (&$log) { $log[] = "before {$ability}"; return $ability === 'root' ? true : null; });
        Gate::after(function ($user, $ability, $result, $arguments) use (&$log) { $log[] = "after {$ability} " . json_encode($result); return $ability === 'rescued' ? true : null; });
        Gate::define('rescued', fn () => false);
        Gate::define('plain', fn () => false);
        $answers = [
            'allowed' => Gate::forUser($user)->allows('edit', 'mine'),
            'denied' => Gate::forUser($user)->allows('edit', 'theirs'),
            'before decides' => Gate::forUser($user)->allows('root'),
            'after can change a denial' => Gate::forUser($user)->allows('rescued'),
            'after does not change when it says null' => Gate::forUser($user)->allows('plain'),
            'an ability that is not defined' => Gate::forUser($user)->allows('nothing'),
            'any and none' => [Gate::forUser($user)->any(['plain', 'edit'], 'mine'), Gate::forUser($user)->none(['plain', 'nothing'])],
            'authorize' => H::t(fn () => Gate::forUser($user)->authorize('plain')),
            'inspect' => (function () use ($user) { $r = Gate::forUser($user)->inspect('edit', 'mine'); return [$r->allowed(), $r->message()]; })(),
            'log' => $log,
        ];
        H::answer($answers);
    }
}

#[Scenario]
final class EventSubscribers
{
    #[Process]
    public function run(): void
    {
        Event::subscribe(OrderSubscriber::class);
        Event::subscribe(new ArraySubscriber());
        Event::dispatch('order.placed', ['order']);
        Event::dispatch('order.shipped', ['order']);
        Event::dispatch('order.other', ['order']);
        H::answer(['subscriber' => Model::recorded('subscriber'), 'listeners' => [Event::hasListeners('order.placed'), Event::hasListeners('order.shipped'), Event::hasListeners('nothing')]]);
    }
}

#[Scenario]
final class CacheMemo
{
    #[Process]
    public function run(): void
    {
        Cache::put('k', 'one');
        $memo = Cache::memo();
        $first = $memo->get('k');
        Cache::put('k', 'two');
        $second = $memo->get('k');
        $direct = Cache::get('k');
        $memo->put('m', 'x');
        $named = Cache::memo('array')->get('k');
        $flushed = (function () use ($memo) { $memo->forget('k'); return [$memo->get('k'), Cache::get('k')]; })();
        H::answer(['first' => $first, 'second read of the memo' => $second, 'direct' => $direct, 'put through the memo' => [Cache::get('m'), $memo->get('m')], 'missing in another store' => $named, 'forget' => $flushed, 'remember' => $memo->remember('r', 60, fn () => 'made'), 'has' => $memo->has('r')]);
    }
}

#[Scenario]
final class HttpSequences
{
    #[Process]
    public function run(): void
    {
        Http::fake([
            'api.example.com/orders' => Http::sequence()->push(['id' => 1], 200)->push('busy', 503)->pushStatus(404)->whenEmpty(Http::response('empty', 500)),
            'api.example.com/users/*' => Http::response(['name' => 'Ana'], 200),
        ]);
        $seen = [];
        for ($i = 0; $i < 5; $i++) {
            $response = Http::get('https://api.example.com/orders');
            $seen[] = [$response->status(), $response->ok(), $response->body()];
        }
        $user = Http::get('https://api.example.com/users/7');
        H::answer(['sequence' => $seen, 'pattern' => [$user->json('name'), $user->successful()], 'failed throws' => H::t(fn () => Http::get('https://api.example.com/orders')->throw()), 'recorded' => count(Http::recorded())]);
    }
}
