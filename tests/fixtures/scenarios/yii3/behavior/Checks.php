<?php

declare(strict_types=1);

namespace Behavior;


use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use App\Ledger\Account;
use App\Ledger\Entry;
use App\Ledger\Item;
use App\Ledger\Label;
use App\Ledger\VersionedAccount;
use App\Ledger\VersionedItem;
use DateTimeImmutable;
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



/** Behavior of the framework, as the real one answers it: each scenario below is made of checks that also ran on the real framework. */
abstract class Yii3Check
{
    public function __construct(protected ConnectionInterface $db, protected CacheInterface $cache, protected MutexFactoryInterface $mutexes)
    {
    }

    protected function account(string $owner = 'ana', int $balance = 0): Account
    {
        $account = new Account();
        $account->owner = $owner;
        $account->deposit($balance);
        $account->save();

        return $account;
    }

    protected function item(string $name = 'a', array $more = []): Item
    {
        $item = new Item();
        $item->name = $name;
        foreach ($more as $property => $value) {
            $item->{$property} = $value;
        }
        $item->save();

        return $item;
    }

    protected function same(mixed $expected, mixed $actual, string $what): void
    {
        if ($expected !== $actual) {
            throw new \Error("{$what}: " . var_export($expected, true) . ' expected, got ' . var_export($actual, true));
        }
    }

    protected function throws(string $class, \Closure $do, string $what): \Throwable
    {
        try {
            $do();
        } catch (\Throwable $error) {
            $this->same(true, $error instanceof $class, $what . ' (' . $error::class . ': ' . $error->getMessage() . ')');

            return $error;
        }
        throw new \Error("{$what}: nothing was thrown");
    }

    protected function reset(): void
    {
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

#[Scenario]
final class Cache extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_34_cache_psr_methods();
        $this->check_y3_32_cache_null_and_false();
        $this->check_y3_33_cache_expiry();
        Model::record('done', 1);
    }

    public function check_y3_34_cache_psr_methods()
    {
        $psr = $this->cache->psr();
        $this->same([true, true, false], [$psr->set('a', 1), $psr->delete('a'), $psr->has('a')], 'set, delete, has');
        $this->same(true, $psr->delete('never'), 'delete of a missing key is true');
        $psr->set('x', 1);
        $psr->set('y', 2);
        $this->same(['x' => 1, 'y' => 2, 'z' => 'd'], iterator_to_array($psr->getMultiple(['x', 'y', 'z'], 'd')), 'getMultiple');
        $this->same(true, $psr->clear(), 'clear');
        $this->same(false, $psr->has('x'), 'cleared');
    }

    public function check_y3_32_cache_null_and_false()
    {
        $calls = 0;
        $null = function () use (&$calls) { ++$calls; return null; };
        $this->cache->getOrSet('n', $null, 60);
        $this->cache->getOrSet('n', $null, 60);
        $this->same(2, $calls, 'null is not cached by getOrSet');
        $false = function () use (&$calls) { ++$calls; return false; };
        $this->cache->getOrSet('f', $false, 60);
        $this->cache->getOrSet('f', $false, 60);
        $this->same(3, $calls, 'false is');
        $this->cache->psr()->set('z', null);
        $this->same([false, null], [$this->cache->psr()->has('z'), $this->cache->psr()->get('z', 'd')], 'null through psr: has() is false, get() gives null and not the default');
    }

    public function check_y3_33_cache_expiry()
    {
        $psr = $this->cache->psr();
        $psr->set('a', 1, 10);
        $psr->set('b', 2);
        Model::passTime(9);
        $this->same([1, 2], [$psr->get('a'), $psr->get('b')], 'before');
        Model::passTime(1);
        $this->same([null, 2, false], [$psr->get('a'), $psr->get('b'), $psr->has('a')], 'at the second of expiry');
        $this->same([true, false], [$psr->set('c', 1, 0), $psr->has('c')], 'ttl 0 is already expired');
    }
}

#[Scenario]
final class C01QueryResultsAreStrings extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_01_query_results_are_strings();
        Model::record('done', 1);
    }

    public function check_y3_01_query_results_are_strings()
    {
        $this->account('ana', 90);
        $this->same(['owner' => 'ana', 'balance' => '90'], $this->db->select(['owner', 'balance'])->from('account')->one(), 'one() of a plain query');
        $this->same([['id' => '1']], $this->db->select('id')->from('account')->all(), 'all()');
        $this->same(['90'], $this->db->select('balance')->from('account')->column(), 'column()');
        $this->same('90', $this->db->select('balance')->from('account')->scalar(), 'scalar()');
    }
}

#[Scenario]
final class C02AggregateTypes extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_02_aggregate_types();
        Model::record('done', 1);
    }

    public function check_y3_02_aggregate_types()
    {
        $this->account('ana', 90);
        $this->account('bob', 10);
        $q = $this->db->createQuery()->from('account');
        $this->same([2, '100', '50.0000', '90', '10'], [$q->count(), $q->sum('balance'), $q->average('balance'), $q->max('balance'), $q->min('balance')], 'aggregates of a plain query');
        $this->same([2, '100'], [Account::query()->count(), Account::query()->sum('balance')], 'aggregates of an active query');
        $this->same(null, Account::query()->where(['id' => 99])->sum('balance'), 'sum of nothing');
    }
}

#[Scenario]
final class C03CommandResultTypes extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_03_command_result_types();
        Model::record('done', 1);
    }

    public function check_y3_03_command_result_types()
    {
        $this->account('ana', 90);
        $command = $this->db->createCommand('SELECT id, balance FROM account');
        $this->same([['id' => '1', 'balance' => '90']], $command->queryAll(), 'queryAll');
        $this->same(['id' => '1', 'balance' => '90'], $this->db->createCommand('SELECT id, balance FROM account')->queryOne(), 'queryOne');
        $this->same([null, false, '1'], [$this->db->createCommand('SELECT id FROM account WHERE id = 9')->queryOne(), $this->db->createCommand('SELECT id FROM account WHERE id = 9')->queryScalar(), $this->db->createCommand('SELECT id FROM account')->queryScalar()], 'queryOne of nothing, queryScalar');
        $this->same(['1'], $this->db->createCommand('SELECT id FROM account')->queryColumn(), 'queryColumn');
    }
}

#[Scenario]
final class C04IdsAreStrings extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_04_ids_are_strings();
        Model::record('done', 1);
    }

    public function check_y3_04_ids_are_strings()
    {
        $this->same(['id' => '1'], $this->db->createCommand()->insertReturningPks('account', ['owner' => 'a']), 'insertReturningPks');
        $this->same('1', $this->db->getLastInsertId(), 'getLastInsertId');
        $account = new Account();
        $account->owner = 'b';
        $account->save();
        $this->same([2, 'integer'], [$account->id, gettype($account->id)], 'the id of a record follows its property type');
    }
}

#[Scenario]
final class C06JsonAndArrays extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_06_json_and_arrays();
        Model::record('done', 1);
    }

    public function check_y3_06_json_and_arrays()
    {
        $item = $this->item('j', ['data' => ['a' => [1, 2]]]);
        $this->same(['a' => [1, 2]], Item::findByPk(1)->data, 'an array property and a json column');
        $this->same('{"a": [1, 2]}', $this->db->createCommand('SELECT data FROM item')->queryScalar(), 'what is stored: MySQL writes its own text');
    }
}

#[Scenario]
final class C12RecordState extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_12_record_state();
        Model::record('done', 1);
    }

    public function check_y3_12_record_state()
    {
        $account = new Account();
        $this->same([true, ['opened_at' => null, 'balance' => 0, 'version' => 0], null], [$account->isNew(), $account->newValues(), $account->oldValue('owner')], 'a new record has the defaults of its properties as new values');
        $account->owner = 'ana';
        $this->same([['owner' => 'ana', 'opened_at' => null, 'balance' => 0, 'version' => 0], true], [$account->newValues(), $account->isPropertyChanged('owner')], 'new values');
        $account->save();
        $this->same([false, [], ['owner' => 'ana', 'balance' => 0, 'version' => 0, 'id' => 1]], [$account->isNew(), $account->newValues(), array_intersect_key($account->oldValues(), array_flip(['owner', 'balance', 'version', 'id']))], 'after save');
        $account->markPropertyChanged('owner');
        $this->same([['owner' => 'ana'], true], [$account->newValues(), $account->isChanged()], 'markPropertyChanged');
    }
}

#[Scenario]
final class C14InsertUpdateDeleteOfWrongState extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_14_insert_update_delete_of_wrong_state();
        Model::record('done', 1);
    }

    public function check_y3_14_insert_update_delete_of_wrong_state()
    {
        $account = $this->account();
        $this->throws(\Yiisoft\Db\Exception\InvalidCallException::class, fn () => $account->insert(), 'insert of a saved record');
        $new = new Account();
        $new->owner = 'new';
        $this->throws(\Yiisoft\Db\Exception\InvalidCallException::class, fn () => $new->update(), 'update of a new record');
        $this->same(0, $new->delete(), 'delete of a new record is a delete of nothing');
        $this->same([1, true], [$account->delete(), $account->isNew()], 'delete');
        $this->same(0, $account->delete(), 'delete twice');
    }
}

#[Scenario]
final class C20DbErrors extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_20_db_errors();
        Model::record('done', 1);
    }

    public function check_y3_20_db_errors()
    {
        $this->account('ana');
        $e = $this->throws(IntegrityException::class, fn () => $this->account('ana'), 'unique');
        $this->same(['23000', 1062], [$e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null], 'codes');
        $this->same([true, true, true], [str_contains($e->getMessage(), 'Duplicate entry'), str_contains($e->getMessage(), 'The SQL being executed was'), $e->getPrevious() instanceof \PDOException], 'message');
        $e = $this->throws(Exception::class, fn () => $this->db->createCommand('SELECT nothing FROM account')->queryAll(), 'unknown column');
        $this->same([false, '42S22', 1054], [$e instanceof IntegrityException, $e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null], 'unknown column: codes');
        $e = $this->throws(Exception::class, fn () => $this->db->createCommand('SELECT * FROM nothing')->queryAll(), 'unknown table');
        $this->same(['42S02', 1146], [$e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null], 'unknown table: codes');
    }
}

#[Scenario]
final class C21ValueErrors extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_21_value_errors();
        Model::record('done', 1);
    }

    public function check_y3_21_value_errors()
    {
        $e = $this->throws(Exception::class, fn () => $this->item(str_repeat('x', 21)), 'a name longer than 20');
        $this->same([1406, false], [$e->errorInfo[1] ?? null, $e instanceof IntegrityException], 'data too long');
        $this->throws(Exception::class, fn () => $this->item('b', ['qty' => 3000000000]), 'out of range');
        $e = $this->throws(IntegrityException::class, fn () => $this->db->createCommand()->insert('item', ['name' => null])->execute(), 'null');
        $this->same(1048, $e->errorInfo[1] ?? null, 'null: code');
        $e = $this->throws(Exception::class, fn () => $this->db->createCommand()->insert('item', ['qty' => 1])->execute(), 'no value for name');
        $this->same([1364, true], [$e->errorInfo[1] ?? null, $e instanceof IntegrityException], 'no default: an integrity error in Yii 3');
    }
}

#[Scenario]
final class C35MutexBasics extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_35_mutex_basics();
        Model::record('done', 1);
    }

    public function check_y3_35_mutex_basics()
    {
        $a = $this->mutexes->create('m');
        $this->same([true, false], [$a->acquire(), $a->acquire()], 'acquire twice');
        $b = $this->mutexes->create('m');
        $this->same(false, $b->acquire(), 'another object of the same name');
        $a->release();
        $this->same([true, null], [$b->acquire(), $b->release()], 'after release');
        $a->release();
        $this->same(true, $this->mutexes->create('m')->acquire(), 'a mutex that is not held can be released again');
    }
}

#[Scenario]
final class C36MutexException extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_36_mutex_exception();
        Model::record('done', 1);
    }

    public function check_y3_36_mutex_exception()
    {
        $held = $this->mutexes->createAndAcquire('m');
        $e = $this->throws(MutexLockedException::class, fn () => $this->mutexes->createAndAcquire('m'), 'locked');
        $this->same('Unable to acquire the "m" mutex.', $e->getMessage(), 'message');
        $held->release();
        $this->same(true, $this->mutexes->createAndAcquire('m') !== null, 'free again');
    }
}

#[Scenario]
final class C37MutexReleaseByAnotherObject extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_37_mutex_release_by_another_object();
        Model::record('done', 1);
    }

    public function check_y3_37_mutex_release_by_another_object()
    {
        $a = $this->mutexes->create('m');
        $a->acquire();
        $this->mutexes->create('m')->release();
        $this->same(true, $this->mutexes->create('m')->acquire(), 'the process lock is by name, not by object: another object released it');
    }
}

#[Scenario]
final class C40Synchronizer extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_40_synchronizer();
        Model::record('done', 1);
    }

    public function check_y3_40_synchronizer()
    {
        $sync = new Synchronizer($this->mutexes);
        $this->same('r', $sync->execute('s', fn () => 'r'), 'returns what the callback returns');
        $this->throws(\DomainException::class, fn () => $sync->execute('s', function () { throw new \DomainException(); }), 'an exception goes through');
        $this->same('again', $sync->execute('s', fn () => 'again'), 'and the mutex is free again');
        $held = $this->mutexes->createAndAcquire('s');
        $this->throws(MutexLockedException::class, fn () => $sync->execute('s', fn () => 1), 'locked');
    }
}

#[Scenario]
final class C42UnknownPropertyAndDynamicProperties extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_42_unknown_property_and_dynamic_properties();
        Model::record('done', 1);
    }

    public function check_y3_42_unknown_property_and_dynamic_properties()
    {
        $account = new Account();
        $account->set('nothing', 1);
        $this->same([1, false, true], [$account->get('nothing'), $account->hasProperty('nothing'), $account->hasProperty('owner')], 'set of an unknown property goes through as a dynamic property');
    }
}

#[Scenario]
final class C44DatetimeProperties extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_44_datetime_properties();
        Model::record('done', 1);
    }

    public function check_y3_44_datetime_properties()
    {
        $account = new Account();
        $account->owner = 'd';
        $account->opened_at = new DateTimeImmutable('2026-01-01 10:00:00.123456');
        $account->save();
        $this->same(['2026-01-01 10:00:00', null], [$this->db->createCommand('SELECT opened_at FROM account')->queryScalar(), Account::query()->findByPk(1)->opened_at->format('u') === '000000' ? null : 'micro'], 'seconds only, the column is DATETIME');
        $other = new Account();
        $other->owner = 'e';
        $other->opened_at = new DateTimeImmutable('2026-01-01 10:00:00', new \DateTimeZone('America/Sao_Paulo'));
        $other->save();
        $this->same('2026-01-01 13:00:00', $this->db->createCommand("SELECT opened_at FROM account WHERE owner = 'e'")->queryScalar(), 'a date with a time zone is written in UTC');
    }
}

#[Scenario]
final class C45ConnectionProvider extends Yii3Check
{
    #[Process]
    public function run(): void
    {
        $this->check_y3_45_connection_provider();
        Model::record('done', 1);
    }

    public function check_y3_45_connection_provider()
    {
        $this->same(true, \Yiisoft\Db\Connection\ConnectionProvider::has(), 'has');
        $this->throws(\InvalidArgumentException::class, fn () => \Yiisoft\Db\Connection\ConnectionProvider::get('other'), 'unknown name');
    }
}
