<?php

namespace Scenarios;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** BUG: the last unit is sold twice, whatever the data that the factories made up. */
#[Scenario]
class OversellWithFactories
{
    public function setUp(): void
    {
        User::factory()->count(2)->create();
        Product::factory()->create(['stock' => 1, 'price' => 10]);
    }

    #[Process]
    public function first(OrderService $orders): void
    {
        $orders->placeUnsafe(User::find(1), Product::find(1), 1);
    }

    #[Process]
    public function second(OrderService $orders): void
    {
        $orders->placeUnsafe(User::find(2), Product::find(1), 1);
    }

    #[Invariant]
    public function stockIsNeverNegative(): bool
    {
        return Product::where('stock', '<', 0)->doesntExist();
    }

    #[AtEnd]
    public function noMoreOrdersThanStock(): bool
    {
        return Order::count() <= 1;
    }
}

/** ok: the same with the row locked. */
#[Scenario]
class LockedWithFactories
{
    public function setUp(): void
    {
        User::factory()->count(2)->create();
        Product::factory()->create(['stock' => 1, 'price' => 10]);
    }

    #[Process]
    public function first(OrderService $orders): void
    {
        $orders->place(User::find(1), Product::find(1), 1);
    }

    #[Process]
    public function second(OrderService $orders): void
    {
        $orders->place(User::find(2), Product::find(1), 1);
    }

    #[AtEnd]
    public function noMoreOrdersThanStock(): bool
    {
        return Order::count() === 1 && Product::find(1)->stock === 0;
    }
}
