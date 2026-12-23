<?php

declare(strict_types=1);

namespace Behavior;

use App\Ledger\Account;
use App\Ledger\Entry;
use App\Ledger\Label;
use App\Ledger\VersionedAccount;
use DateTimeImmutable;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;
use Yiisoft\ActiveRecord\NotFoundException;
use Yiisoft\ActiveRecord\OptimisticLockException;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Mutex\Exception\MutexLockedException;
use Yiisoft\Mutex\MutexFactoryInterface;
use Yiisoft\Mutex\Synchronizer;

/** What the packages of Yii 3 document, statement by statement. */
#[Scenario]
class Yii3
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
    public function run(ConnectionInterface $db, CacheInterface $cache, MutexFactoryInterface $mutexes): void
    {
        // Records
        $ana = new Account();
        $ana->owner = 'ana';
        $ana->opened_at = new DateTimeImmutable('2026-01-01 10:00:00');
        $ana->deposit(100);
        $this->same([true, ['owner', 'opened_at', 'balance', 'version']], [$ana->isNew(), array_keys($ana->newValues())], 'new: the properties as the class declares them');
        $ana->save();
        $this->same([1, false, false], [$ana->id, $ana->isNew(), $ana->isChanged()], 'saved');
        $read = Account::query()->findByPk(1);
        $this->same(['ana', 100, '10:00'], [$read->owner, $read->getBalance(), $read->opened_at->format('H:i')], 'read');
        $this->same([false, 0], [$read->isChanged(), $read->update()], 'nothing changed');
        $read->withdraw(10);
        $this->same([['balance' => 90], 100], [$read->newValues(), $read->oldValue('balance')], 'new and old values');
        $this->same(1, $read->update(), 'update');
        $double = new Account();
        $double->owner = 'ana';
        $error = $this->throws(IntegrityException::class, fn () => $double->save(), 'unique');
        $this->same(1062, $error->errorInfo[1], 'errorInfo');
        $this->same(true, $ana->refresh() && $ana->getBalance() === 90, 'refresh');
        $ana->set('nothing', 1);
        $this->same([1, false], [$ana->get('nothing'), $ana->hasProperty('nothing')], 'set() of a property that is not declared makes a dynamic one');

        // Queries
        $bob = new Account();
        $bob->owner = 'bob';
        $bob->save();
        $this->same(3, $bob->id, 'the insert that failed took number 2');
        $this->same(['bob', 'ana'], $db->select('owner')->from('account')->orderBy(['id' => SORT_DESC])->column(), 'column');
        $this->same([['owner' => 'ana', 'balance' => '90'], null], [$db->select(['owner', 'balance'])->from('{{%account}}')->where(['id' => 1])->one(), $db->createQuery()->from('account')->where(['id' => 9])->one()], 'one');
        $this->throws(\LogicException::class, fn () => Account::query()->where(['id' => 1])->where(['id' => 2]), 'where() only once');
        $this->same('bob', Account::query()->where(['id' => 1])->setWhere(['and', ['>', 'id', 1], ['like', 'owner', 'o']])->one()->owner, 'setWhere');
        $this->same(2, Account::query()->andWhere(['or', ['balance' => 0], '[[balance]] > :n'], [':n' => 50])->count(), 'or and parameters');
        $this->same('0', (string) $db->createCommand('SELECT COUNT(*) FROM account WHERE id > :id', [':id' => 5])->queryScalar(), 'queryScalar');

        // Relations
        foreach ([[1, 5, 'a'], [1, 7, null]] as [$account, $amount, $request]) {
            $entry = new Entry();
            $entry->account_id = $account;
            $entry->amount = $amount;
            $entry->request = $request;
            $entry->save();
        }
        $this->same([5, 7], array_map(fn (Entry $entry) => $entry->amount, $ana->getEntries()), 'hasMany');
        $this->same(true, $ana->getEntries()[0]->relation('account') === $ana, 'inverseOf');
        $this->same('ana', Entry::findOne(['request' => 'a'])->relation('account')->owner, 'hasOne');
        $label = new Label();
        $label->name = 'vip';
        $label->save();
        $ana->link('labels', $label);
        $this->same(['vip', 'ana'], [$ana->relation('labels')[0]->name, Label::query()->one()->accounts[0]->owner], 'viaTable, both ways');
        $all = Account::query()->with('entries', 'labels')->orderBy('id')->all();
        $this->same([2, 1, [], []], [count($all[0]->relation('entries')), count($all[0]->relation('labels')), $all[1]->relation('entries'), $all[1]->relation('labels')], 'with');
        $this->same(['ana'], Account::query()->innerJoinWith('entries')->where(['>', 'entry.amount', 6])->select('account.owner')->column(), 'innerJoinWith');
        $this->throws(NotFoundException::class, fn () => Entry::findByPkOrFail(9), 'findByPkOrFail');

        // Writing without records
        $this->same(1, $bob->updateAll(['balance' => new Expression('balance + :n', [':n' => 4])], ['id' => 3]), 'updateAll');
        $bob->updateCounters(['balance' => 1]);
        $this->same(5, Account::query()->findByPk(3)->getBalance(), 'updateCounters');
        $this->same(['id' => '4'], $db->createCommand()->insertReturningPks('account', ['owner' => 'cid']), 'insertReturningPks');
        $db->createCommand()->upsert('account', ['owner' => 'cid', 'balance' => 8])->execute();
        $db->createCommand()->insertBatch('label', [['new'], ['old']], ['name'])->execute();
        $this->same([8, 3], [(int) Account::query()->where(['owner' => 'cid'])->sum('balance'), Label::query()->count()], 'upsert and insertBatch');
        [$one, $two] = [VersionedAccount::query()->findByPk(1), VersionedAccount::query()->findByPk(1)];
        $one->withdraw(1);
        $one->save();
        $two->withdraw(2);
        $this->throws(OptimisticLockException::class, fn () => $two->save(), 'optimistic lock');
        $this->same([1, 0], [$ana->delete(), Entry::query()->count()], 'delete');

        // Transactions
        $this->throws(\DomainException::class, fn () => $db->transaction(function () use ($bob) { $bob->deleteAll(); throw new \DomainException(); }), 'rethrown');
        $this->same(2, Account::query()->count(), 'rolled back');
        $outer = $db->beginTransaction();
        $bob->updateAll(['balance' => 1], ['id' => 3]);
        $inner = $db->beginTransaction();
        $bob->updateAll(['balance' => 2], ['id' => 3]);
        $inner->rollBack();
        $outer->commit();
        $this->same([1, false], [Account::query()->findByPk(3)->getBalance(), $outer->isActive()], 'a savepoint');
        $this->throws(Exception::class, fn () => $outer->commit(), 'inactive');

        // Others
        $calls = 0;
        $compute = function () use (&$calls) { return ++$calls; };
        $this->same([1, 1, true], [$cache->getOrSet('n', $compute, 60), $cache->getOrSet('n', $compute), $cache->psr()->has('n')], 'cache');
        $mutex = $mutexes->createAndAcquire('m');
        $this->throws(MutexLockedException::class, fn () => (new Synchronizer($mutexes))->execute('m', fn () => 1), 'mutex');
        $mutex->release();
        $this->same(1, (new Synchronizer($mutexes))->execute('m', fn () => 1), 'free again');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
