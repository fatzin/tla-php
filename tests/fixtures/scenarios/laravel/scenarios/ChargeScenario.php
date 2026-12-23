<?php

namespace Scenarios;

use App\Enums\OrderStatus;
use App\Jobs\ChargeOrder;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Bind;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** The provider charges and then its answer is lost: the job is tried again. */
#[Scenario]
#[Bind('config.services.pay.token', 'test')]
class ChargeScenario
{
    protected bool $withKey = false;

    public function setUp(): void
    {
        $product = Product::create(['name' => 'Lamp', 'stock' => 5, 'price' => 50]);
        $product->orders()->create(['quantity' => 2]);
    }

    public function boot(): void
    {
        Http::fake(['pay.example.com/*' => function ($request) {
            $key = $request->data()['key'];
            if ($key === null || !in_array($key, Model::recorded('keys'), true)) {
                Model::record('charges', $request->data()['amount']);
                Model::record('keys', $key);
            }
            Model::mayThrow(new ConnectionException('timeout'));

            return Http::response(['ok' => true]);
        }]);
    }

    #[Process]
    public function pay(): void
    {
        ChargeOrder::dispatch(Order::find(1), $this->withKey);
    }

    #[AtEnd]
    public function chargedOnce(): bool
    {
        return Model::recorded('charges') === [100];
    }
}

#[Scenario]
#[Bind('config.services.pay.token', 'test')]
class ChargeWithKeyScenario extends ChargeScenario
{
    protected bool $withKey = true;

    #[AtEnd]
    public function paidOrFailed(): bool
    {
        return Order::find(1)->status === OrderStatus::Paid || Model::failed() === ['ChargeOrder'];
    }
}
