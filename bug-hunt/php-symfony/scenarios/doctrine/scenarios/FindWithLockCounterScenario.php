<?php
namespace Scen;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\{Account, Audit, Counter};
use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

#[Scenario]
final class FindWithLockCounterScenario
{
    public function setUp(EntityManagerInterface $em): void { $em->persist(new Counter(1)); $em->flush(); }

    #[Process(times: 2)]
    public function buy(EntityManagerInterface $em): void
    {
        try {
            $em->wrapInTransaction(function () use ($em): void {
                $em->find(Counter::class, 1, LockMode::PESSIMISTIC_WRITE)->take();
            });
            Model::record('sold', 1);
        } catch (\DomainException) {
        }
    }

    #[Invariant]
    public function notOversold(): bool { return count(Model::recorded('sold')) <= 1; }
}
