<?php
namespace Scen;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\{Account, Audit, Stock};
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** Documentation: "$em->lock($entity, LockMode::PESSIMISTIC_WRITE)" takes the row lock of an entity that is already loaded. */
#[Scenario]
final class LockAfterReadScenario
{
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Stock()); $em->flush(); }

    #[Process(times: 2)]
    public function buy(EntityManagerInterface $em): void
    {
        try {
            $em->wrapInTransaction(function () use ($em): void {
                $stock = $em->find(Stock::class, 1);          // plain read
                $em->lock($stock, LockMode::PESSIMISTIC_WRITE); // lock afterwards: the entity is NOT read again
                $stock->take();
            });
            Model::record('sold', 1);
        } catch (\DomainException) {
        }
    }

    // Real: lock() only sends SELECT ... FOR UPDATE for the id; the in-memory $left stays what the first read said.
    #[Invariant]
    public function notOversold(): bool { return count(Model::recorded('sold')) <= 1; }
}
