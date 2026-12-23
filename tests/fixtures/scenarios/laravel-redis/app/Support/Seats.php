<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;

/** Counts the seats left of a show in Redis, in front of the database. */
class Seats
{
    public function open(int $show, int $seats): void
    {
        Redis::set("seats:{$show}", $seats);
    }

    public function takeCarelessly(int $show): bool
    {
        if ((int) Redis::get("seats:{$show}") < 1) {
            return false;
        }
        Redis::decr("seats:{$show}");

        return true;
    }

    public function take(int $show): bool
    {
        if (Redis::decr("seats:{$show}") >= 0) {
            return true;
        }
        Redis::incr("seats:{$show}");

        return false;
    }
}
