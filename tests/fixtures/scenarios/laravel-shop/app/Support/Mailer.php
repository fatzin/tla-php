<?php

namespace App\Support;

class Mailer
{
    public static int $made = 0;

    public function __construct(public Transport $transport, public string $from = 'shop@example.com')
    {
        self::$made++;
    }
}
