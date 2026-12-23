<?php

namespace Scenarios;

use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Two customers buy the last unit at the same time. */
#[Scenario]
class PlaceOrderScenario
{
    public function setUp(): void
    {
        Product::create(['name' => 'Lamp', 'stock' => 1, 'price' => 50]);
    }

    #[Process(times: 2)]
    public function buy(OrderService $orders): void
    {
        $orders->place(1, 1);
    }

    #[Invariant]
    public function stockIsNeverNegative(): bool
    {
        return Product::where('stock', '<', 0)->doesntExist();
    }

    #[Invariant]
    public function nothingIsSoldTwice(): bool
    {
        return Order::active()->sum('quantity') <= 1;
    }
}

/** The same with the product locked. */
#[Scenario]
class PlaceOrderLockedScenario extends PlaceOrderScenario
{
    #[Process(times: 2)]
    public function buy(OrderService $orders): void
    {
        $orders->placeLocked(1, 1);
    }
}
