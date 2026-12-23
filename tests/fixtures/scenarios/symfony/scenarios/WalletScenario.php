<?php

namespace Scenarios;

use App\Entity\Wallet;
use App\Service\WalletService;
use Doctrine\ORM\EntityManagerInterface;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

#[Scenario]
class WalletScenario
{
    public function setUp(EntityManagerInterface $em): void
    {
        $em->persist(new Wallet('Ana', 100));
        $em->flush();
    }

    #[Process(times: 2)]
    public function spend(WalletService $wallets): void
    {
        $wallets->spendRaw(1, 60);
        Model::record('spent', 60);
    }

    #[Invariant]
    public function onlyWhatThereWas(): bool
    {
        return array_sum(Model::recorded('spent')) <= 100;
    }
}

#[Scenario]
class WalletVersionScenario extends WalletScenario
{
    #[Process(times: 2)]
    public function spend(WalletService $wallets): void
    {
        $wallets->spendVersioned(1, 60);
        Model::record('spent', 60);
    }
}

#[Scenario]
class WalletLockScenario extends WalletScenario
{
    #[Process(times: 2)]
    public function spend(WalletService $wallets): void
    {
        $wallets->spendWithLock(1, 60);
        Model::record('spent', 60);
    }
}
