<?php

namespace App\Entity;

enum BookingStatus: string
{
    case New = 'new';
    case Paid = 'paid';
}
