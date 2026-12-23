<?php
namespace Scen;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\{Account, Audit, Stock};
use TlaPhp\Php\Attribute\{AtEnd, Invariant, Process, Scenario};
use TlaPhp\Php\Model;

/** "Find or create" by e-mail, guarded by a unique index; the loser reads the winner's row and writes an audit line. */
#[Scenario]
final class UniqueRaceScenario
{
    #[Process(times: 2)]
    public function register(EntityManagerInterface $em): void
    {
        $account = $em->getRepository(Account::class)->findOneBy([]);
        if ($account === null) {
            try {
                $em->persist(new Account('a@example.com'));
                $em->flush();
            } catch (UniqueConstraintViolationException) {
                // lost the race: the row exists now
            }
        }
        $em->persist(new Audit('registered'));
        $em->flush();
        Model::record('done', 1);
    }

    #[AtEnd]
    public function everyoneFinished(): bool { return count(Model::recorded('done')) === 2; }
}
