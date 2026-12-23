<?php

namespace App\Support;

class SmtpTransport implements Transport
{
    public function name(): string { return 'smtp'; }
}
