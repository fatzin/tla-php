<?php
namespace Scen;

use Symfony\Component\Lock\LockFactory;
use TlaPhp\Php\Attribute\{Invariant, AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** The same job refreshes the lock (ttl 10 s) every 5 s. */
#[Scenario]
final class LateRefreshScenario
{
    #[Process(times: 2)]
    public function job(LockFactory $factory): void
    {
        $lock = $factory->createLock('nightly-report', 10);
        if (!$lock->acquire()) {
            return;
        }
        Model::record('in', 1);
        sleep(11);
        $lock->refresh();
        sleep(5);
        $lock->refresh();
        sleep(5);
        $lock->release();
        Model::record('out', 1);
    }

    // At most one job may be between "in" and "out".
    #[Invariant]
    public function oneAtATime(): bool
    {
        return count(Model::recorded('in')) - count(Model::recorded('out')) <= 1;
    }
}
