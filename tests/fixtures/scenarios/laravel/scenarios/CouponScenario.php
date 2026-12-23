<?php

namespace Scenarios;

use App\Models\Coupon;
use App\Services\CouponService;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** A coupon for one use, two customers. */
#[Scenario]
class CouponScenario
{
    public function setUp(): void
    {
        Coupon::create(['code' => 'WELCOME', 'uses' => 0, 'max_uses' => 1]);
    }

    #[Process(times: 2)]
    public function redeem(CouponService $coupons): void
    {
        if ($coupons->redeemLockInside('WELCOME')) {
            Model::record('discounts');
        }
    }

    #[Invariant]
    public function usedOnce(): bool
    {
        return count(Model::recorded('discounts')) <= 1;
    }
}

#[Scenario]
class CouponFixedScenario extends CouponScenario
{
    #[Process(times: 2)]
    public function redeem(CouponService $coupons): void
    {
        if ($coupons->redeemLockOutside('WELCOME')) {
            Model::record('discounts');
        }
    }
}
