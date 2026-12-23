<?php

namespace Behavior;

use Auction\Model\Lot;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Exception\InvalidQueryException;
use Laminas\Db\ResultSet\HydratingResultSet;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;
use Laminas\Db\TableGateway\TableGateway;
use Laminas\Hydrator\ClassMethodsHydrator;
use Laminas\Hydrator\ReflectionHydrator;
use Laminas\ServiceManager\Exception\ContainerModificationsNotAllowedException;
use Laminas\ServiceManager\Exception\ServiceNotCreatedException;
use Laminas\ServiceManager\Exception\ServiceNotFoundException;
use Laminas\ServiceManager\Factory\InvokableFactory;
use Laminas\ServiceManager\ServiceManager;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

class Person
{
    private int $id = 0;
    private string $name = '';

    public function getId(): int { return $this->id; }
    public function setId(int $id): void { $this->id = $id; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = strtoupper($name); }
}

class Gadget
{
    public function __construct(public array $options = []) {}
}

/** What laminas-db documents, statement by statement. */
#[Scenario]
class Laminas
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

    public function setUp(): void
    {
        Model::table('people', ['name' => 'string', 'age' => '?int'], [['name']]);
        Model::table('pets', ['owner_id' => 'int', 'name' => 'string']);
        Model::table('things', ['name' => 'string', 'age' => '?int'], [['name']]);
    }

    #[Process]
    public function run(Adapter $adapter): void
    {
        // Table gateway
        $people = new TableGateway('people', $adapter);
        $this->same(1, $people->insert(['name' => 'Ana', 'age' => 30]), 'affected rows');
        $this->same('1', $people->getLastInsertValue(), 'the id is a string');
        $people->insert(['name' => 'Bob', 'age' => 20]);
        $people->insert(['name' => 'Cid', 'age' => null]);
        $rows = $people->select(['name' => 'Ana']);
        $this->same(['Ana', 30, 1], [$rows->current()->name, $rows->current()['age'], count($rows)], 'rows have both forms');
        $this->same(null, $people->select(['name' => 'Nobody'])->current(), 'none');
        $this->same(['Bob', 'Ana'], array_column($people->select(fn (Select $select) => $select->where(['age' => [20, 30]])->order('age ASC')->limit(5))->toArray(), 'name'), 'a function');
        $this->same(1, $people->update(['age' => new Expression('age + ?', [5])], ['name' => 'Ana', 'age < ?' => 31]), 'expression');
        $this->same(1, $people->delete(['age' => null]), 'null is IS NULL');

        // Where
        $where = new Where();
        $where->greaterThan('age', 30)->or->nest()->equalTo('name', 'Bob')->and->isNotNull('age')->unnest();
        $this->same(2, count($people->select($where)), 'nest');
        $where = (new Where())->like('name', 'A%')->notIn('id', [7])->between('age', 1, 99);
        $this->same(1, count($people->select($where)), 'other conditions');

        // Select with joins, groups and expressions
        $pets = new TableGateway('pets', $adapter);
        $pets->insert(['owner_id' => 1, 'name' => 'Rex']);
        $sql = new Sql($adapter);
        $select = $sql->select(['p' => 'people'])->columns(['name', 'half' => new Expression('p.age / 5')])->join(['t' => 'pets'], 't.owner_id = p.id', ['pets' => new Expression('COUNT(t.id)')], Select::JOIN_LEFT)->group('p.id')->order(['p.name' => 'DESC']);
        $result = (new ResultSet(ResultSet::TYPE_ARRAY))->initialize($sql->prepareStatementForSqlObject($select)->execute());
        $this->same([['name' => 'Bob', 'pets' => 0], ['name' => 'Ana', 'pets' => 1]], array_map(fn ($row) => ['name' => $row['name'], 'pets' => $row['pets']], $result->toArray()), 'join');

        // Hydrators
        $typed = new TableGateway('people', $adapter, null, new HydratingResultSet(new ClassMethodsHydrator(), new Person()));
        $this->same('ANA', $typed->select(['id' => 1])->current()->getName(), 'by methods');
        $typed = new TableGateway('people', $adapter, null, new HydratingResultSet(new ReflectionHydrator(), new Person()));
        $this->same('Ana', $typed->select(['id' => 1])->current()->getName(), 'by properties');

        // Adapter and transactions
        $this->same('Bob', $adapter->query('SELECT * FROM people WHERE name = ?', ['Bob'])->current()->name, 'query');
        $this->same(1, $adapter->query('SELECT id FROM people WHERE id = 1 FOR UPDATE', Adapter::QUERY_MODE_EXECUTE)->count(), 'execute');
        $this->same(2, $adapter->createStatement('UPDATE people SET age = :age')->execute(['age' => 1])->getAffectedRows(), 'statement');
        $error = $this->throws(InvalidQueryException::class, fn () => $people->insert(['name' => 'Bob']), 'unique');
        $this->same('23000', $error->getPrevious()->getCode(), 'the error of PDO is inside');
        $connection = $adapter->getDriver()->getConnection();
        $connection->beginTransaction();
        $people->insert(['name' => 'Dan']);
        $connection->beginTransaction();
        $people->insert(['name' => 'Eva']);
        $connection->commit();
        $this->same(true, $connection->inTransaction(), 'still open');
        $connection->rollback();
        $this->same([false, 2], [$connection->inTransaction(), count($people->select())], 'an inner commit commits nothing');

        // What the table gateway answers
        $things = new TableGateway('things', $adapter);
        $this->same(null, $things->getLastInsertValue(), 'no insert yet');
        $things->insert(['name' => 'Ana', 'age' => 30]);
        $things->insert(['name' => 'Bob', 'age' => 20]);
        $things->insert(['name' => 'Cid']);
        $this->same(['3', '3', '0'], [$things->getLastInsertValue(), $connection->getLastGeneratedValue(), (function () use ($things, $connection) { $things->update(['age' => 1], ['name' => 'Cid']); return $connection->getLastGeneratedValue(); })()], 'the id of the last insert, and 0 after a statement that is not one');
        $this->same([1, 0, 0, 3], [$things->update(['age' => 31], ['name' => 'Ana']), $things->update(['age' => 31], ['name' => 'Ana']), $things->update(['age' => 1], ['name' => 'Nobody']), $things->update(['age' => 7])], 'update counts the rows it changed');
        $this->same([3, 0, 0], [count($things->select([])), count($things->select(['id' => []])), count($things->select(fn (Select $select) => $select->where((new Where())->notIn('id', []))))], 'an empty condition is all rows; an empty IN list, and NOT IN of it, match nothing');
        $this->same(['Bob'], array_column($things->select(fn (Select $select) => $select->order('id ASC')->limit(1)->offset(1))->toArray(), 'name'), 'limit and offset');
        $this->throws(\Laminas\Db\Sql\Exception\InvalidArgumentException::class, fn () => (new Select('things'))->limit('x'), 'limit must be a number');

        // A result set is read once, and only forwards
        $rows = $things->select();
        $names = [];
        foreach ($rows as $row) {
            $names[] = $row->name;
        }
        $this->same([['Ana', 'Bob', 'Cid'], 3], [$names, count($rows)], 'read once, and counted');
        $error = $this->throws(\Laminas\Db\Adapter\Exception\RuntimeException::class, function () use ($rows) { foreach ($rows as $row) {} }, 'a second pass');
        $this->same('This result is a forward only result set, calling rewind() after moving forward is not supported', $error->getMessage(), 'a second pass: message');
        $buffered = $things->select();
        $buffered->buffer();
        $this->same([['Ana', 'Bob', 'Cid'], ['Ana', 'Bob', 'Cid'], true], [array_column($buffered->toArray(), 'name'), array_column($buffered->toArray(), 'name'), $buffered->isBuffered()], 'a buffered one is read again');
        $started = $things->select();
        $started->current();
        $this->throws(\Laminas\Db\ResultSet\Exception\RuntimeException::class, fn () => $started->buffer(), 'too late to buffer');
        $this->same([3, ['Ana', 'Bob', 'Cid']], [count($things->select()), array_column($things->select()->toArray(), 'name')], 'counting does not use up the rows');

        // Errors
        $error = $this->throws(InvalidQueryException::class, fn () => $things->insert(['name' => 'Ana']), 'duplicate');
        $this->same([true, '23000', 1062], [str_starts_with($error->getMessage(), "Statement could not be executed (23000 - 1062 - Duplicate entry 'Ana' for key '"), $error->getPrevious()->errorInfo[0], $error->getPrevious()->errorInfo[1]], 'message and codes');
        $error = $this->throws(InvalidQueryException::class, fn () => $things->update(['nothing' => 1], ['id' => 1]), 'unknown column');
        $this->same(['42S22', 1054], [$error->getPrevious()->errorInfo[0], $error->getPrevious()->errorInfo[1]], 'unknown column: codes');
        $error = $this->throws(\PDOException::class, fn () => $adapter->query('SELECT nothing FROM things', Adapter::QUERY_MODE_EXECUTE), 'a query that is run at once throws what PDO throws');
        $this->same('42S22', $error->errorInfo[0], 'a query that is run at once: code');
        $error = $this->throws(\Laminas\Db\Adapter\Exception\RuntimeException::class, fn () => $connection->rollback(), 'rollback without a transaction');
        $this->same('Must call beginTransaction() before you can rollback', $error->getMessage(), 'rollback without a transaction: message');
        $error = $this->throws(\PDOException::class, fn () => $connection->commit(), 'commit without a transaction');
        $this->same('There is no active transaction', $error->getMessage(), 'commit without a transaction: message');
        $this->same(["`people`", "'a\\'b'"], [$adapter->getPlatform()->quoteIdentifier('people'), $adapter->getPlatform()->quoteValue("a'b")], 'quotes');

        // Service manager
        $services = new ServiceManager(['factories' => [Lot::class => InvokableFactory::class], 'aliases' => ['lot' => Lot::class], 'services' => ['config' => ['a' => 1]]]);
        $this->same(true, $services->get('lot') === $services->get(Lot::class), 'shared');
        $this->throws(ServiceNotFoundException::class, fn () => $services->get('nothing'), 'unknown service');
        $services = new ServiceManager(['factories' => [Gadget::class => InvokableFactory::class, 'broken' => function () { throw new \RuntimeException('inside'); }], 'aliases' => ['a' => Gadget::class, 'b' => 'a'], 'shared' => [Gadget::class => false]]);
        $this->same([false, true, true], [$services->get('b') === $services->get('a'), $services->has('b'), $services->has('nothing') === false], 'a service that is not shared, an alias of an alias');
        $this->same([['x' => 1], []], [$services->build(Gadget::class, ['x' => 1])->options, $services->get(Gadget::class)->options], 'build() with options');
        $services = new ServiceManager(['factories' => [Gadget::class => InvokableFactory::class], 'shared_by_default' => false]);
        $this->same(false, $services->get(Gadget::class) === $services->get(Gadget::class), 'shared_by_default');
        $services = new ServiceManager(['factories' => ['broken' => function () { throw new \RuntimeException('inside'); }, 'failing' => fn () => intdiv(1, 0)]]);
        $error = $this->throws(ServiceNotCreatedException::class, fn () => $services->get('broken'), 'a factory that throws');
        $this->same([\RuntimeException::class, 'Service with name "broken" could not be created. Reason: inside'], [get_class($error->getPrevious()), $error->getMessage()], 'a factory that throws: the cause is kept');
        $this->throws(\DivisionByZeroError::class, fn () => $services->get('failing'), 'an Error of PHP is not wrapped');
        $services->setService('late', 1);
        $this->throws(ContainerModificationsNotAllowedException::class, fn () => $services->setService('late', 2), 'a service that exists is not replaced');
        $this->same(1, $services->get('late'), 'it stays');
        Model::record('done');
    }

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}
