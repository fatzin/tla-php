<?php

namespace Scenarios;

use App\Jobs\Step;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers/BatchChecks.json. One worker, so that the order is the same.

/** What the batch row says, as the callbacks and the end see it. */
function batchState(string $id): array
{
    $batch = Bus::findBatch($id);

    return $batch === null ? ['gone'] : ['total' => $batch->totalJobs, 'pending' => $batch->pendingJobs, 'failed' => $batch->failedJobs, 'finished' => $batch->finished(), 'cancelled' => $batch->cancelled(), 'progress' => $batch->progress(), 'name' => $batch->name, 'failedIds' => count($batch->failedJobIds), 'failures' => $batch->hasFailures()];
}

function seen(): array
{
    $seen = [];
    foreach (['ran', 'then', 'catch', 'finally', 'failure', 'progress', 'sees', 'closure', 'events'] as $list) {
        if (Model::recorded($list) !== []) {
            $seen[$list] = Model::recorded($list);
        }
    }
    $seen['failed jobs'] = Model::failed();
    $seen['waiting'] = Model::waiting();

    return $seen;
}

#[Scenario]
final class BatchRuns
{
    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a'), new Step('b'), new Step('c')])
            ->name('import')
            ->then(function (Batch $batch) { Model::record('then', [$batch->name, $batch->totalJobs, $batch->pendingJobs, $batch->finished()]); })
            ->catch(function (Batch $batch, \Throwable $e) { Model::record('catch', $e->getMessage()); })
            ->finally(function (Batch $batch) { Model::record('finally', [$batch->processedJobs(), $batch->finished()]); })
            ->dispatch();
        Model::record('id', $batch->id);
        Model::record('after dispatch', [$batch::class, $batch->totalJobs, $batch->pendingJobs, $batch->failedJobs, $batch->name, $batch->finished(), $batch->cancelled()]);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0]), 'after dispatch' => Model::recorded('after dispatch')[0], 'rows' => DB::table('job_batches')->count()]);
    }
}

#[Scenario]
final class BatchFails
{
    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a'), new Step('b', 'fail'), new Step('c', 'skippable'), new Step('d')])
            ->then(function (Batch $batch) { Model::record('then', 1); })
            ->catch(function (Batch $batch, \Throwable $e) { Model::record('catch', [$e->getMessage(), $batch->failedJobs, $batch->cancelled()]); })
            ->finally(function (Batch $batch) { Model::record('finally', [$batch->failedJobs, $batch->pendingJobs]); })
            ->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchAllowsFailures
{
    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a'), new Step('b', 'fail'), new Step('c')])
            ->allowFailures()
            ->progress(function (Batch $batch) { Model::record('progress', [$batch->progress(), $batch->failedJobs]); })
            ->then(function (Batch $batch) { Model::record('then', 1); })
            ->catch(function (Batch $batch, \Throwable $e) { Model::record('catch', $e->getMessage()); })
            ->finally(function (Batch $batch) { Model::record('finally', [$batch->failedJobs, $batch->pendingJobs, $batch->cancelled()]); })
            ->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchFailureCallbacks
{
    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a', 'fail'), new Step('b', 'fail')])
            ->allowFailures([function (Batch $batch, \Throwable $e) { Model::record('failure', $e->getMessage()); }])
            ->catch(function (Batch $batch, \Throwable $e) { Model::record('catch', $e->getMessage()); })
            ->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchCancelsItself
{
    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a'), new Step('b', 'cancel'), new Step('c', 'skippable'), new Step('d')])
            ->then(function (Batch $batch) { Model::record('then', 1); })
            ->finally(function (Batch $batch) { Model::record('finally', [$batch->cancelled(), $batch->finished()]); })
            ->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchAddsJobs
{
    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a', 'add'), new Step('b', 'sees')])
            ->then(function (Batch $batch) { Model::record('then', [$batch->totalJobs, $batch->pendingJobs]); })
            ->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchWithClosuresAndChains
{
    #[Process]
    public function dispatch(): void
    {
        $name = 'closure';
        $batch = Bus::batch([
            function () use ($name) { Model::record('closure', "{$name} 1"); },
            [new Step('c1'), new Step('c2')],
            new Step('plain'),
        ])->then(function (Batch $batch) { Model::record('then', [$batch->totalJobs, $batch->pendingJobs]); })->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchProgressAndEvents
{
    /** Listeners that a request adds are not in the worker: boot() runs in every process. */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Bus\Events\BatchDispatched::class, fn ($event) => Model::record('events', 'dispatched'));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Bus\Events\BatchStarted::class, fn ($event) => Model::record('events', 'started'));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Bus\Events\BatchFinished::class, fn ($event) => Model::record('events', 'finished'));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Bus\Events\BatchCanceled::class, fn ($event) => Model::record('events', 'canceled'));
    }

    #[Process]
    public function dispatch(): void
    {
        $batch = Bus::batch([new Step('a'), new Step('b'), new Step('c')])
            ->before(function (Batch $batch) { Model::record('events', ['before', $batch->totalJobs]); })
            ->progress(function (Batch $batch) { Model::record('progress', $batch->progress()); })
            ->dispatch();
        Model::record('id', $batch->id);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class BatchLookups
{
    #[Process]
    public function dispatch(): void
    {
        $empty = Bus::batch([])->name('empty')->dispatch();
        $batch = Bus::batch([new Step('a')])->dispatch();
        Model::record('id', $batch->id);
        Model::record('lookups', [
            'unknown' => Bus::findBatch('nothing'),
            'empty batch' => [$empty->totalJobs, $empty->finished(), $empty->progress()],
            'fresh is a new object' => $batch->fresh() !== $batch,
            'to array keys' => array_keys($batch->toArray()),
            'a job that is not batchable' => H::m(fn () => Bus::batch([new \stdClass()])),
            'a job that is a closure is accepted' => Bus::batch([fn () => 1])::class,
        ]);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['lookups' => Model::recorded('lookups')[0], 'seen' => seen(), 'batch' => batchState(Model::recorded('id')[0])]);
    }
}

#[Scenario]
final class ChainCatches
{
    #[Process]
    public function dispatch(): void
    {
        Bus::chain([new Step('a'), new Step('b', 'fail'), new Step('c')])
            ->catch(function (\Throwable $e) { Model::record('catch', $e->getMessage()); })
            ->dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen()]);
    }
}

#[Scenario]
final class ChainRuns
{
    #[Process]
    public function dispatch(): void
    {
        Bus::chain([new Step('a'), function () { Model::record('closure', 'between'); }, new Step('c')])->onConnection('database')->dispatch();
        Step::withChain([new Step('w2')])->dispatch('w1');
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => seen()]);
    }
}

#[Scenario]
final class ClosureJobs
{
    #[Process]
    public function dispatch(): void
    {
        $id = 7;
        dispatch(function () use ($id) { Model::record('closure', ['ran', $id]); });
        dispatch(function () { throw new \RuntimeException('closure failed'); })->onQueue('default');
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['seen' => ['closure' => Model::recorded('closure'), 'failed jobs' => count(Model::failed()), 'waiting' => Model::waiting()]]);
    }
}
