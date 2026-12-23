<?php

namespace Scenarios;

use App\Service\OrderService;
use Cake\ORM\TableRegistry;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Two orders for the last unit. */
#[Scenario]
class OrderScenario
{
    public function setUp(): void
    {
        $locator = TableRegistry::getTableLocator();
        $locator->get('Customers')->saveOrFail($locator->get('Customers')->newEntity(['email' => 'ana@example.com']));
        $locator->get('Products')->saveOrFail($locator->get('Products')->newEntity(['name' => 'Lamp', 'stock' => 1]));
    }

    #[Process(times: 2)]
    public function buy(OrderService $orders): void
    {
        $orders->place(1, 1, 1);
    }

    #[Invariant]
    public function nothingIsSoldTwice(): bool
    {
        $query = TableRegistry::getTableLocator()->get('OrderItems')->find();

        return (int) $query->select(['total' => $query->func()->sum('quantity')])->first()->total <= 1;
    }
}

#[Scenario]
class OrderLockedScenario extends OrderScenario
{
    #[Process(times: 2)]
    public function buy(OrderService $orders): void
    {
        $orders->placeLocked(1, 1, 1);
    }
}
