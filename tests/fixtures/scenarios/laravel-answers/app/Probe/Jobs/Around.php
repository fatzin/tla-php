<?php

namespace App\Probe\Jobs;

use TlaPhp\Php\Model;

class Around
{
    public function __construct(private string $name)
    {
    }

    public function handle($job, $next)
    {
        Model::record('log', $this->name . ' before');
        $next($job);
        Model::record('log', $this->name . ' after');
    }
}
