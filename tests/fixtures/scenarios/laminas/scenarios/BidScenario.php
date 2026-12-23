<?php

namespace Scenarios;

use Auction\Service\BidService;
use Laminas\ServiceManager\ServiceManager;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Container;
use TlaPhp\Php\Model;

/** Two bids for the same lot. */
#[Scenario]
class BidScenario
{
    public function boot(Container $container): void
    {
        $config = require __DIR__ . '/../module/Auction/config/module.config.php';
        $services = new ServiceManager($config['service_manager']);
        $container->bind(BidService::class, fn () => $services->get(BidService::class));
    }

    public function setUp(): void
    {
        Model::table('lots', ['title' => 'string', 'highest' => 'int', 'winner' => '?string']);
        Model::table('bids', ['lot_id' => 'int', 'bidder' => 'string', 'amount' => 'int']);
        Model::insert('lots', ['title' => 'Vase', 'highest' => 10]);
    }

    #[Process]
    public function ana(BidService $bids): void
    {
        $bids->bid(1, 'ana', 20);
    }

    #[Process]
    public function bob(BidService $bids): void
    {
        $bids->bid(1, 'bob', 30);
    }

    #[Invariant]
    public function theLotShowsTheHighestBid(): bool
    {
        $amounts = array_column(Model::rows('bids'), 'amount');

        return $amounts === [] || Model::rows('lots')[0]['highest'] === max($amounts);
    }
}

#[Scenario]
class BidSafelyScenario extends BidScenario
{
    #[Process]
    public function ana(BidService $bids): void
    {
        $bids->bidSafely(1, 'ana', 20);
    }

    #[Process]
    public function bob(BidService $bids): void
    {
        $bids->bidSafely(1, 'bob', 30);
    }
}
