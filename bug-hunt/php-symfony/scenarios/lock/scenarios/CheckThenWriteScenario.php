<?php
namespace Scen;

use Symfony\Component\Lock\LockFactory;
use TlaPhp\Php\Attribute\{Invariant, AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** The job checks isAcquired() and writes 15 s later. */
#[Scenario]
final class CheckThenWriteScenario
{
    #[Process(times: 2)]
    public function job(LockFactory $factory): void
    {
        $lock = $factory->createLock('nightly-report', 10);
        if (!$lock->acquire()) {
            return;
        }
        Model::record('in', 1);
        if ($lock->isAcquired()) {
            sleep(15);
            Model::record('write', 1);
        }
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
