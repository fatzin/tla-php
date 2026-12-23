<?php

namespace App\Service;

use App\Entity\Wallet;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Lock\LockFactory;

final class WalletService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ManagerRegistry $registry,
        private Connection $db,
        private LockFactory $locks,
    ) {
    }

    /** The version of the entity makes the second of two writers fail, and it tries again. */
    public function spendVersioned(int $id, int $amount): void
    {
        for ($attempt = 1; ; $attempt++) {
            $wallet = $this->em->find(Wallet::class, $id);
            $wallet->spend($amount);
            try {
                $this->em->flush();

                return;
            } catch (OptimisticLockException $error) {
                if ($attempt === 2) {
                    throw $error;
                }
                $this->em = $this->registry->resetManager();
            }
        }
    }

    /** SQL that writes what PHP computed from an old read. */
    public function spendRaw(int $id, int $amount): void
    {
        $balance = $this->db->fetchOne('SELECT balance FROM wallet WHERE id = :id', ['id' => $id]);
        if ($balance < $amount) {
            throw new \DomainException('Not enough money');
        }
        $this->db->executeStatement('UPDATE wallet SET balance = :balance WHERE id = :id', ['balance' => $balance - $amount, 'id' => $id]);
    }

    public function spendWithLock(int $id, int $amount): void
    {
        $lock = $this->locks->createLock("wallet-{$id}", 30);
        $lock->acquire(true);
        try {
            $this->spendRaw($id, $amount);
        } finally {
            $lock->release();
        }
    }
}
