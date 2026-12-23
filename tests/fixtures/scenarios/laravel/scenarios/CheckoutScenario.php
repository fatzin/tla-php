<?php

namespace Scenarios;

use App\Enums\OrderStatus;
use App\Http\Controllers\OrderController;
use App\Http\Requests\PlaceOrderRequest;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\Http;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Bind;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** A job dispatched inside a transaction, with a worker already waiting. */
#[Scenario]
#[Bind('config.services.pay.token', 'test')]
class CheckoutScenario
{
    public function setUp(): void
    {
        Product::create(['name' => 'Lamp', 'stock' => 5, 'price' => 50]);
    }

    public function boot(): void
    {
        Http::fake(['pay.example.com/*' => Http::response(['ok' => true])]);
    }

    protected function request(): PlaceOrderRequest
    {
        return PlaceOrderRequest::create('/orders', 'POST', ['product_id' => 1, 'quantity' => 2]);
    }

    #[Process]
    public function checkout(OrderController $controller): void
    {
        $controller->store($this->request());
    }

    #[AtEnd]
    public function orderIsPaid(): bool
    {
        return Order::first()->status === OrderStatus::Paid && Product::first()->stock === 3;
    }
}

#[Scenario]
#[Bind('config.services.pay.token', 'test')]
class CheckoutAfterCommitScenario extends CheckoutScenario
{
    #[Process]
    public function checkout(OrderController $controller): void
    {
        $controller->storeAfterCommit($this->request());
    }
}

/** A queue that is a table of the same database: the job appears with the order. */
#[Scenario]
#[Bind('config.services.pay.token', 'test')]
#[Bind('config.queue.default', 'database')]
class CheckoutDatabaseQueueScenario extends CheckoutScenario
{
}
