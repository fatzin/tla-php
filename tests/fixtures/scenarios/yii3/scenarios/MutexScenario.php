<?php

declare(strict_types=1);

namespace Scenarios;

use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;
use Yiisoft\Mutex\MutexFactoryInterface;

/** Whoever has the mutex may be slow, so the wait may time out. */
#[Scenario]
final class MutexScenario
{
    #[Process(times: 2)]
    public function import(MutexFactoryInterface $mutexes): void
    {
        $mutex = $mutexes->create('import');
        if (!$mutex->acquire(5)) {
            return;
        }
        Model::step('works');
        $mutex->release();
        Model::record('imported', 1);
    }

    #[AtEnd]
    public function bothImported(): bool
    {
        return count(Model::recorded('imported')) === 2;
    }
}
