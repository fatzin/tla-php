<?php

namespace App\Message;

final readonly class ChargeBooking
{
    public function __construct(public int $bookingId)
    {
    }
}
