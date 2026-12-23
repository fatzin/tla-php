<?php
namespace Scen;

use Symfony\Component\Lock\LockFactory;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** A nightly job: whoever gets the lock does the work, the other one skips. One of the two processes may die (kill, OOM) between two steps. */
#[Scenario(crashes: 1)]
final class CrashHoldingLockScenario
{
    #[Process(times: 2)]
    public function job(LockFactory $factory): void
    {
        $lock = $factory->createLock('nightly-report', 300);
        if (!$lock->acquire()) {
            Model::record('skipped', 1);
            return;
        }
        Model::step('work');
        Model::record('done', 1);
        $lock->release();
    }

    // Real: a killed process runs no destructor, so its lock stays for 300 s and the other job has already skipped: nobody did the work.
    #[AtEnd]
    public function theWorkWasDone(): bool
    {
        return count(Model::recorded('done')) >= 1;
    }
}
