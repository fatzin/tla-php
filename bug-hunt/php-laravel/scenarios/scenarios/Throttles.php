<?php

namespace Scenarios;

use App\Jobs\FlakyApi;
use TlaPhp\Php\Attribute\{AtEnd, Process, Scenario};
use TlaPhp\Php\Model;

/** Documented: after 2 exceptions the middleware releases the job for 10 minutes without calling the API. */
#[Scenario]
class ThrottlesExceptionsStopsCalling
{
    #[Process]
    public function start(): void
    {
        FlakyApi::dispatch();
    }

    #[AtEnd]
    public function atMostTwoCallsInTheFirstWindow(): bool
    {
        return count(Model::recorded('calls')) <= 2;
    }
}
