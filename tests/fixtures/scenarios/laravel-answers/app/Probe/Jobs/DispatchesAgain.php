<?php

namespace App\Probe\Jobs;

use TlaPhp\Php\Model;

/** A middleware that tries to dispatch the same job again before it lets the job through, and releases the job once. */
class DispatchesAgain
{
    public function handle($job, $next)
    {
        if ($job->attempts() === 1) {
            UniqueUntil::dispatch();
            Model::record('log', 'waiting after dispatching again: ' . count(Model::waiting()));
            $job->release(5);

            return;
        }
        $next($job);
    }
}
