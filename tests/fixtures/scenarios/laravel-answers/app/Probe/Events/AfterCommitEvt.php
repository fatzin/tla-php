<?php

namespace App\Probe\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class AfterCommitEvt implements ShouldDispatchAfterCommit
{
    public function __construct(public string $name = 'e')
    {
    }
}
