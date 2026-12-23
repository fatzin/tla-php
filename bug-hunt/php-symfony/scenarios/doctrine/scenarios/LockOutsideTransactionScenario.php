<?php
namespace Scen;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\{Account, Audit, Stock};
use TlaPhp\Php\Attribute\{Process, Scenario};

/** find(..., PESSIMISTIC_WRITE) with no transaction open: Doctrine throws TransactionRequiredException. */
#[Scenario]
final class LockOutsideTransactionScenario
{
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Stock()); $em->flush(); }

    #[Process]
    public function buy(EntityManagerInterface $em): void
    {
        $stock = $em->find(Stock::class, 1, LockMode::PESSIMISTIC_WRITE);
        $stock->take();
        $em->flush();
    }
}
