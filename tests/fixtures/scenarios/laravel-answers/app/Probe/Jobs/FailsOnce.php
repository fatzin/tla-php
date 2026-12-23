<?php

namespace App\Probe\Jobs;

use TlaPhp\Php\Model;

class FailsOnce
{
    public function handle($job, $next)
    {
        Model::record('log', 'mw attempt ' . $job->attempts());
        if ($job->attempts() === 1) {
            throw new \RuntimeException('mw fails');
        }
        $next($job);
    }
}
