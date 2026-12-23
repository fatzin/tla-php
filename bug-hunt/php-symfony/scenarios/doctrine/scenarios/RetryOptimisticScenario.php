<?php
namespace Scen;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use App\Entity\{Account, Audit, Stock};
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** #[ORM\Version] + "retry when the version changed", on the same EntityManager. */
#[Scenario]
final class RetryOptimisticScenario
{
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Stock(2)); $em->flush(); }

    #[Process(times: 2)]
    public function buy(EntityManagerInterface $em): void
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $stock = $em->find(Stock::class, 1);
                $stock->take();
                $em->flush();
                Model::record('sold', 1);

                return;
            } catch (OptimisticLockException) {
                // somebody else was faster: read again and retry
            } catch (\DomainException) {
                return;
            }
        }
    }

    #[Invariant]
    public function notOversold(): bool { return count(Model::recorded('sold')) <= 2; }

    // two units in stock, two buyers: both should get one
    #[AtEnd]
    public function bothBought(): bool { return count(Model::recorded('sold')) === 2; }
}
