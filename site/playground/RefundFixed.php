<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\{AtEnd, Scenario};
use TlaPhp\Php\Model;
use TlaPhp\Php\Rows;

final class Order extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Customer extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class RefundOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(private int $orderId) {}

    public function handle(): void
    {
        DB::transaction(function () {
            $order = Order::lockForUpdate()->findOrFail($this->orderId);
            if ($order->status === 'refunded') {
                return;
            }
            Customer::whereKey($order->customer_id)->increment('credit', $order->total);
            $order->update(['status' => 'refunded']);
        });
    }
}

// A queue may deliver a job once more, for example when a worker dies before it says "done".
#[Scenario(redeliveries: 1)]
final class RefundScenario
{
    public function setUp(): void
    {
        Model::table('customers', ['id' => 'integer', 'credit' => 'integer']);
        Model::table('orders', ['id' => 'integer', 'customer_id' => 'integer', 'total' => 'integer', 'status' => 'string']);
        $customer = Rows::add(Customer::class, ['credit' => 0]);
        $order = Rows::add(Order::class, ['customer_id' => $customer, 'total' => 30, 'status' => 'paid']);
        RefundOrder::dispatch($order);
    }

    #[AtEnd]
    public function moneyComesBackOnce(): bool
    {
        return Customer::firstOrFail()->credit === 30;
    }
}
