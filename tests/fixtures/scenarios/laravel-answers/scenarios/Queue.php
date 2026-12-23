<?php

namespace Scenarios;

use App\Probe\Events\Evt;
use App\Probe\H;
use App\Probe\Jobs\BackoffList;
use App\Probe\Jobs\ChainA;
use App\Probe\Jobs\FailsManually;
use App\Probe\Jobs\MiddlewareJob;
use App\Probe\Jobs\ModelJob;
use App\Probe\Jobs\ModelJobDeleteMissing;
use App\Probe\Jobs\OverlapA;
use App\Probe\Jobs\ReleaseJob;
use App\Probe\Jobs\ReleaseOnce;
use App\Probe\Jobs\ThrowsInMiddleware;
use App\Probe\Jobs\TimedJob;
use App\Probe\Jobs\TriesBackoff;
use App\Probe\Jobs\TriesMethod;
use App\Probe\Jobs\TriesZero;
use App\Probe\Jobs\UniqueJob;
use App\Probe\Jobs\UniqueUntil;
use App\Probe\Listeners\QueuedListener;
use App\Probe\Models\Item;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers.json.

#[Scenario]
final class Q01_TriesBackoff
{
    #[Process]
    public function run(): void
    {
        TriesBackoff::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q02_BackoffList
{
    #[Process]
    public function run(): void
    {
        BackoffList::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q03_Release
{
    #[Process]
    public function run(): void
    {
        ReleaseJob::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q04_ReleaseTries1
{
    #[Process]
    public function run(): void
    {
        ReleaseOnce::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q05_FailException
{
    #[Process]
    public function run(): void
    {
        FailsManually::dispatch('exception');
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q05B_FailString
{
    #[Process]
    public function run(): void
    {
        FailsManually::dispatch('string');
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q06_TriesMethod
{
    #[Process]
    public function run(): void
    {
        TriesMethod::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q07_TriesZero
{
    #[Process]
    public function run(): void
    {
        TriesZero::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q10_UniqueFailed
{
    #[Process]
    public function run(): void
    {
        UniqueJob::dispatch('fail');
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q11_UniqueUntil
{
    #[Process]
    public function run(): void
    {
        UniqueUntil::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q12_OverlapShared
{
    #[Process]
    public function run(): void
    {
        OverlapA::dispatch(true);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q12B_OverlapOwnKey
{
    #[Process]
    public function run(): void
    {
        OverlapA::dispatch(false);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q13_ChainFail
{
    #[Process]
    public function run(): void
    {
        Bus::chain([new ChainA('A'), new ChainA('B', 'fail'), new ChainA('C')])->dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q13B_ChainRelease
{
    #[Process]
    public function run(): void
    {
        Bus::chain([new ChainA('A', 'release'), new ChainA('B')])->dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q13C_ChainProperty
{
    #[Process]
    public function run(): void
    {
        ChainA::dispatch('A')->chain([new ChainA('B'), new ChainA('C')]);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q17_MiddlewareOrder
{
    #[Process]
    public function run(): void
    {
        MiddlewareJob::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q18_MiddlewareThrows
{
    #[Process]
    public function run(): void
    {
        ThrowsInMiddleware::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q19_ModelDeleted
{
    #[Process]
    public function run(): void
    {
        $item = Item::create(['name' => 'gone']);
        ModelJob::dispatch($item)->delay(10);
        $item->delete();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q19B_ModelDeletedQuiet
{
    #[Process]
    public function run(): void
    {
        $item = Item::create(['name' => 'gone']);
        ModelJobDeleteMissing::dispatch($item)->delay(10);
        $item->delete();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q19C_ModelChanged
{
    #[Process]
    public function run(): void
    {
        $item = Item::create(['name' => 'old', 'qty' => 1]);
        ModelJob::dispatch($item)->delay(10);
        $item->update(['name' => 'new', 'qty' => 2]);
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}

#[Scenario]
final class Q43_Delay
{
    #[Process]
    public function run(): void
    {
        TimedJob::dispatch()->delay(30);
        TimedJob::dispatch()->delay(now()->addMinutes(2));
        TimedJob::dispatch()->delay(new \DateInterval('PT90S'));
        TimedJob::dispatch();
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(['log' => Model::recorded('log')]);
    }
}

#[Scenario]
final class Q47_QueuedListener
{
    #[Process]
    public function run(): void
    {
        Event::listen(Evt::class, QueuedListener::class);
        Event::dispatch(new Evt('one'));
    }

    #[AtEnd]
    public function end(): bool
    {
        H::answer(H::state());
    }
}
