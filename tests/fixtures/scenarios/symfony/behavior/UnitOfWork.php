<?php

namespace Behavior;

use App\Entity\Account;
use App\Entity\Box;
use App\Entity\Item;
use App\Entity\Room;
use App\Service\Level;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\TransactionRequiredException;
use Doctrine\Persistence\ManagerRegistry;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What Doctrine's unit of work and DBAL do around transactions, locks and versions: every answer is what the real classes gave. */
#[Scenario]
class UnitOfWork
{
    private function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    private function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    #[Process]
    public function run(EntityManagerInterface $em, Connection $db, ManagerRegistry $registry): void
    {
        Level::$db = $db;
        $rows = fn (string $sql) => $db->fetchFirstColumn($sql);

        // The callbacks run inside the transaction of the flush, but PrePersist and PreRemove, which run when the entity is given
        $em->persist($account = new Account('a', 10));
        $em->flush();
        $account->setBalance(11);
        $em->flush();
        $em->clear();
        $em->remove($em->find(Account::class, 1));
        $em->flush();
        $this->same(['PrePersist a level 0', 'PostPersist a level 1', 'PreUpdate a level 1', 'PostUpdate a level 1', 'PostLoad a level 0', 'PreRemove a level 0', 'PostRemove a level 1'], Model::recorded('events'), 'callbacks and transactions');

        // Cascades and removal of what was never written: PreRemove still runs, the row never exists
        $em->persist($never = new Account('never', 1));
        $em->remove($never);
        $em->flush();
        $this->same(['PrePersist never level 0', 'PreRemove never level 0'], array_slice(Model::recorded('events'), 7), 'removal of a new entity');
        $this->same([], $rows('SELECT name FROM account'), 'nothing was written');

        // Inserts come before deletes in a flush, so a unique value cannot be given to a new row in the flush that removes the old one
        $em->persist($x = new Account('x', 1));
        $em->flush();
        $em->remove($x);
        $em->persist(new Account('x', 2));
        $this->throws(UniqueConstraintViolationException::class, fn () => $em->flush(), 'insert before delete');
        $this->same(false, $em->isOpen(), 'closed by the failed flush');
        $this->same([1], array_map('intval', $rows('SELECT balance FROM account')), 'rolled back');
        $registry->resetManager();
        $db->executeStatement('DELETE FROM account');

        // An exception in wrapInTransaction() closes the manager and rolls back
        $this->throws(\RuntimeException::class, fn () => $em->wrapInTransaction(function ($em) { $em->persist(new Account('w', 1)); $em->flush(); throw new \RuntimeException('no'); }), 'the exception of the closure');
        $this->same([false, 0, 0], [$em->isOpen(), $db->getTransactionNestingLevel(), (int) $db->fetchOne('SELECT COUNT(*) FROM account')], 'closed, rolled back');
        $this->throws(EntityManagerClosed::class, fn () => $em->persist(new Account('v', 1)), 'persist on a closed manager');
        $this->throws(EntityManagerClosed::class, fn () => $em->flush(), 'flush on a closed manager');
        $this->throws(EntityManagerClosed::class, fn () => $em->wrapInTransaction(fn () => 1), 'wrapInTransaction on a closed manager');
        $this->same(null, $em->find(Account::class, 1), 'find does not mind');
        $registry->resetManager();

        // A closure that rolled the connection back itself: its own exception comes out
        $error = $this->throws(\RuntimeException::class, fn () => $em->wrapInTransaction(function () use ($db) { $db->insert('box', ['label' => 'x']); $db->rollBack(); throw new \RuntimeException('after my own rollback'); }), 'after a rollback of its own');
        $this->same('after my own rollback', $error->getMessage(), 'the application\'s exception');
        $this->same([0, 0], [$db->getTransactionNestingLevel(), (int) $db->fetchOne('SELECT COUNT(*) FROM box')], 'nothing left');
        $registry->resetManager();

        // A flush that fails inside the transaction of the application: the savepoint is gone, the outer transaction stays
        $em->persist(new Account('u', 1));
        $em->flush();
        $db->beginTransaction();
        $db->executeStatement("INSERT INTO account (name, balance, version) VALUES ('before', 1, 1)");
        $em->persist(new Account('u', 2));
        $this->throws(UniqueConstraintViolationException::class, fn () => $em->flush(), 'unique inside a transaction');
        $this->same([false, 1, true], [$em->isOpen(), $db->getTransactionNestingLevel(), $db->isTransactionActive()], 'the outer transaction is still there');
        $db->commit();
        $this->same(['u', 'before'], $rows('SELECT name FROM account ORDER BY id'), 'and can be committed');
        $registry->resetManager();
        $db->executeStatement('DELETE FROM account');

        // Savepoints
        $levels = [];
        $db->beginTransaction();
        $levels[] = $db->getTransactionNestingLevel();
        $db->insert('box', ['label' => 'outer']);
        $db->beginTransaction();
        $levels[] = $db->getTransactionNestingLevel();
        $db->insert('box', ['label' => 'inner']);
        $db->rollBack();
        $levels[] = $db->getTransactionNestingLevel();
        $db->commit();
        $levels[] = $db->getTransactionNestingLevel();
        $this->same([[1, 2, 1, 0], ['outer']], [$levels, $rows('SELECT label FROM box ORDER BY id')], 'inner rollback');
        $db->beginTransaction();
        $db->beginTransaction();
        $db->insert('box', ['label' => 'kept?']);
        $db->commit();
        $db->rollBack();
        $this->same(['outer'], $rows('SELECT label FROM box ORDER BY id'), 'outer rollback');
        $result = $db->transactional(function (Connection $db) {
            $db->insert('box', ['label' => 'a']);
            try {
                $db->transactional(function (Connection $db) { $db->insert('box', ['label' => 'b']); throw new \RuntimeException('inner'); });
            } catch (\RuntimeException) {
            }

            return 'value';
        });
        $this->same(['value', ['outer', 'a']], [$result, $rows('SELECT label FROM box ORDER BY id')], 'transactional() inside transactional()');
        $db->beginTransaction();
        $db->insert('box', ['label' => 'twice']);
        $this->throws(UniqueConstraintViolationException::class, fn () => $db->insert('box', ['label' => 'twice']), 'an error inside a transaction');
        $db->insert('box', ['label' => 'after']);
        $db->commit();
        $this->same(['outer', 'a', 'twice', 'after'], $rows('SELECT label FROM box ORDER BY id'), 'only the statement is undone');
        $db->executeStatement('DELETE FROM box');

        // Without a transaction, and marked for rollback only
        $error = $this->throws(NoActiveTransaction::class, fn () => $db->commit(), 'commit without a transaction');
        $this->same('There is no active transaction.', $error->getMessage(), 'its message');
        $this->throws(NoActiveTransaction::class, fn () => $db->rollBack(), 'rollBack without a transaction');
        $db->beginTransaction();
        $db->setRollbackOnly();
        $this->same(true, $db->isRollbackOnly(), 'marked');
        $this->throws(CommitFailedRollbackOnly::class, fn () => $db->commit(), 'a commit of what is marked for rollback only');
        $db->rollBack();
        $this->same(0, $db->getTransactionNestingLevel(), 'and the rollback is possible');

        // Optimistic locking: somebody else wrote between the read and the flush
        $em->persist($o = new Account('o', 100));
        $em->flush();
        $em->clear();
        $o = $em->find(Account::class, $o->getId());
        $db->executeStatement('UPDATE account SET balance = 50, version = version + 1 WHERE name = ?', ['o']);
        $o->setBalance(70);
        $error = $this->throws(OptimisticLockException::class, fn () => $em->flush(), 'the version moved');
        $this->same('The optimistic lock on an entity failed.', $error->getMessage(), 'its message');
        $this->same([true, false, 1], [$error->getEntity() === $o, $em->isOpen(), $o->getVersion()], 'the entity, the manager, the version in memory');
        $this->same(['50', '2'], array_map('strval', array_values($db->fetchAssociative('SELECT balance, version FROM account WHERE name = ?', ['o']))), 'the row is theirs');
        $registry->resetManager();
        $em->clear();
        $o = $em->find(Account::class, $o->getId());
        $error = $this->throws(OptimisticLockException::class, fn () => $em->lock($o, LockMode::OPTIMISTIC, 7), 'lock() with another version');
        $this->same('The optimistic lock failed, version 7 was expected, but is actually 2', $error->getMessage(), 'its message');
        $em->lock($o, LockMode::OPTIMISTIC, 2);
        $em->persist($room = new Room('Optimistic', 1));
        $em->flush();
        $error = $this->throws(OptimisticLockException::class, fn () => $em->lock($room, LockMode::OPTIMISTIC), 'lock() of an entity without version');
        $this->same('Cannot obtain optimistic lock on unversioned entity App\Entity\Room', $error->getMessage(), 'its message');
        $this->throws(OptimisticLockException::class, fn () => $em->find(Account::class, $o->getId(), LockMode::OPTIMISTIC, 9), 'find() with another version');
        $this->same(false, $em->contains(new Account('n', 1)), 'a new entity is not managed');
        $db->executeStatement('DELETE FROM account');
        $db->executeStatement('DELETE FROM room');
        $em->clear();

        // find() of what the manager has: it reads again only for a pessimistic lock, which needs a transaction
        $em->persist($a = new Account('f', 100));
        $em->flush();
        $db->executeStatement('UPDATE account SET balance = 1 WHERE name = ?', ['f']);
        $this->same(100, $em->find(Account::class, $a->getId())->getBalance(), 'find() does not read again');
        $this->same(100, $em->find(Account::class, $a->getId(), LockMode::NONE)->getBalance(), 'not with NONE either');
        $this->throws(TransactionRequiredException::class, fn () => $em->find(Account::class, $a->getId(), LockMode::PESSIMISTIC_READ), 'a lock needs a transaction');
        $this->throws(TransactionRequiredException::class, fn () => $em->lock($a, LockMode::PESSIMISTIC_WRITE), 'lock() too');
        $em->beginTransaction();
        $this->same(1, $em->find(Account::class, $a->getId(), LockMode::PESSIMISTIC_READ)->getBalance(), 'a pessimistic find() reads again');
        $db->executeStatement('UPDATE account SET balance = 3 WHERE name = ?', ['f']);
        $em->lock($a, LockMode::PESSIMISTIC_WRITE);
        $this->same(1, $a->getBalance(), 'lock() does not');
        $em->commit();

        // The row was deleted by someone else: refresh(), lock() and find() with a lock find nothing, and say nothing
        $db->executeStatement('DELETE FROM account');
        $em->beginTransaction();
        $em->lock($a, LockMode::PESSIMISTIC_WRITE);
        $em->refresh($a);
        $this->same($a, $em->find(Account::class, $a->getId(), LockMode::PESSIMISTIC_WRITE), 'the entity that was read stays');
        $em->rollback();
        $this->same(true, $em->isOpen(), 'nothing closed');
        $em->clear();

        // Removing what is gone: the version of a removed entity is not looked at
        $em->persist($v = new Account('v', 1));
        $em->persist($b = new Box('plain'));
        $em->flush();
        $db->executeStatement('DELETE FROM account');
        $db->executeStatement('DELETE FROM box');
        $em->remove($b);
        $em->flush();
        $em->remove($v);
        $em->flush();
        $this->same([true, null], [$em->isOpen(), $v->getId()], 'a removal of a row that is gone');

        // An update of a row that is gone: nothing for an entity without version, a conflict for a versioned one
        $em->persist($v = new Account('v', 1));
        $em->persist($b = new Box('plain'));
        $em->flush();
        $db->executeStatement('DELETE FROM account');
        $db->executeStatement('DELETE FROM box');
        $b->setLabel('changed');
        $em->flush();
        $this->same(true, $em->isOpen(), 'update of nothing');
        $v->setBalance(5);
        $this->throws(OptimisticLockException::class, fn () => $em->flush(), 'update of a versioned row that is gone');
        $registry->resetManager();
        $em->clear();

        // The version goes up when something changed
        $em->persist($c = new Account('c', 1));
        $em->flush();
        $versions = [$c->getVersion()];
        $em->flush();
        $versions[] = $c->getVersion();
        $c->setBalance(2);
        $em->flush();
        $versions[] = $c->getVersion();
        $c->setBalance(2);
        $em->flush();
        $versions[] = $c->getVersion();
        $em->createQuery('UPDATE App\Entity\Account a SET a.balance = 9')->execute();
        $this->same([[1, 1, 2, 2], 2, ['9', '2']], [$versions, $c->getBalance(), array_map('strval', array_values($db->fetchAssociative('SELECT balance, version FROM account')))], 'versions');
        $db->executeStatement('DELETE FROM account');
        $em->clear();

        // A foreign key stops the removal, and closes the manager
        $em->persist($box = new Box('full'));
        $em->flush();
        $db->insert('item', ['box_id' => $box->getId(), 'name' => 'i']);
        $em->remove($box);
        $this->throws(ForeignKeyConstraintViolationException::class, fn () => $em->flush(), 'a row refers to it');
        $this->same([false, 0, 1], [$em->isOpen(), $db->getTransactionNestingLevel(), (int) $db->fetchOne('SELECT COUNT(*) FROM box')], 'and nothing changed');
        $registry->resetManager();
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
