<?php

namespace App\Support;

class LogTransport implements Transport
{
    public function name(): string { return 'log'; }
}
