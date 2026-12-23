<?php

namespace Scenarios;

use App\Controllers\Tickets;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Two people buy the last ticket through the controller. */
#[Scenario]
class SellScenario
{
    public function setUp(): void
    {
        model('ShowModel')->insert(['title' => 'Hamlet', 'seats_left' => 1]);
    }

    #[Process(times: 2)]
    public function buy(): void
    {
        service('request')->setGlobal('post', ['show' => '1', 'email' => 'ana@example.com', 'quantity' => '1']);
        $controller = new Tickets();
        $controller->initController(service('request'), service('response'), service('logger'));
        $controller->create();
    }

    #[Invariant]
    public function noSeatIsSoldTwice(): bool
    {
        return (int) db_connect()->table('tickets')->selectSum('quantity')->get()->getRow()->quantity <= 1;
    }
}

#[Scenario]
class SellAtomicallyScenario extends SellScenario
{
    #[Process(times: 2)]
    public function buy(): void
    {
        service('ticketOffice')->sellAtomically(1, 'ana@example.com', 1);
    }
}
