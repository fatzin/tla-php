<?php

namespace App\Services;

use App\Models\Coupon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CouponService
{
    /** The lock is given back when the closure ends, and the transaction commits after that. */
    public function redeemLockInside(string $code): bool
    {
        return DB::transaction(function () use ($code) {
            return Cache::lock("coupon:{$code}", 10)->block(5, fn () => $this->useOnce($code));
        });
    }

    /** The lock is held until the commit. */
    public function redeemLockOutside(string $code): bool
    {
        return Cache::lock("coupon:{$code}", 10)->block(5, function () use ($code) {
            return DB::transaction(fn () => $this->useOnce($code));
        });
    }

    private function useOnce(string $code): bool
    {
        $coupon = Coupon::where('code', $code)->firstOrFail();

        if ($coupon->uses >= $coupon->max_uses) {
            return false;
        }

        $coupon->uses++;
        $coupon->save();

        return true;
    }
}
