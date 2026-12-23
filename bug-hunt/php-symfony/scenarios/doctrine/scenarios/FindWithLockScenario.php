<?php
namespace Scen;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\{Account, Audit, Stock};
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

#[Scenario]
final class FindWithLockScenario
{
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Stock()); $em->flush(); }

    #[Process(times: 2)]
    public function buy(EntityManagerInterface $em): void
    {
        try {
            $em->wrapInTransaction(function () use ($em): void {
                $em->find(Stock::class, 1, LockMode::PESSIMISTIC_WRITE)->take();
            });
            Model::record('sold', 1);
        } catch (\DomainException) {
        }
    }

    #[Invariant]
    public function notOversold(): bool { return count(Model::recorded('sold')) <= 1; }
}
