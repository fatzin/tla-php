<?php

namespace Behavior;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\RawSql;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** The query builder and its results. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class BuilderCheck
{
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

    #[AtEnd]
    public function everythingRan(): bool
    {
        return count(Model::recorded('done')) === 1;
    }
}

#[Scenario]
final class AggregatesEmpty extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        // aggregates of no rows, and the type of what comes back
        $builder = fn () => $db->table('slugs');
        $this->same(null, $builder()->selectSum('hits')->get()->getRow()->hits, 'sum of nothing is null');
        $this->same(null, $builder()->selectMax('hits')->get()->getRow()->hits, 'max of nothing is null');
        $this->same(null, $builder()->selectAvg('hits')->get()->getRow()->hits, 'avg of nothing is null');
        $this->same('0', $builder()->selectCount('id', 'n')->get()->getRow()->n, 'count of nothing is 0, as text');
        $this->same(0, $builder()->countAllResults(), 'countAllResults is an int');
        $this->same(0, $builder()->countAll(), 'countAll is an int');
        $slugs->insert(['slug' => 'a', 'hits' => 2]);
        $slugs->insert(['slug' => 'b', 'hits' => 5]);
        $this->same('7', $builder()->selectSum('hits')->get()->getRow()->hits, 'sum');
        $this->same('5', $builder()->selectMax('hits')->get()->getRow()->hits, 'max');
        $this->same('3.5000', $builder()->selectAvg('hits')->get()->getRow()->hits, 'avg');
        $this->same(['hits' => '7'], $builder()->selectSum('hits')->get()->getRowArray(), 'sum as an array');
        $this->same(['total' => '7'], $builder()->selectSum('hits', 'total')->get()->getRowArray(), 'sum with an alias');
        Model::record('done');
    }
}

#[Scenario]
final class Like extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        $shows->insert(['title' => 'Hamlet', 'seats_left' => 1]);
        $shows->insert(['title' => '100% Macbeth', 'seats_left' => 1]);
        $shows->insert(['title' => 'Othello', 'seats_left' => 1]);
        $n = fn ($b) => $b->countAllResults();
        $this->same(1, $n($db->table('shows')->like('title', 'amle')), 'both sides');
        $this->same(1, $n($db->table('shows')->like('title', 'Ham', 'after')), 'after');
        $this->same(0, $n($db->table('shows')->like('title', 'Ham', 'before')), 'before');
        $this->same(1, $n($db->table('shows')->like('title', 'ello', 'before')), 'before matches');
        $this->same(1, $n($db->table('shows')->like('title', 'HAMLET')), 'case: MySQL ignores it');
        $this->same(1, $n($db->table('shows')->like('title', 'H_mlet')), 'a _ in the text is a wildcard');
        $this->same(1, $n($db->table('shows')->like('title', '100%')), 'a % in the text');
        $this->same(1, $n($db->table('shows')->like('title', '1%0')), 'a % inside is a wildcard');
        $this->same(2, $n($db->table('shows')->notLike('title', 'Ham')), 'notLike');
        $this->same(2, $n($db->table('shows')->like('title', 'Ham')->orLike('title', 'Oth')), 'orLike');
        Model::record('done');
    }
}

#[Scenario]
final class BuilderReturns extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        $this->same(true, $db->table('slugs')->insert(['slug' => 'a']), 'insert returns true');
        $this->same(1, $db->insertID(), 'insertID');
        $this->same(true, $db->table('slugs')->where('id', 99)->update(['hits' => 1]), 'update of nothing returns true');
        $this->same(true, $db->table('slugs')->where('id', 99)->delete(), 'delete of nothing returns true');
        $result = $db->table('slugs')->get();
        $this->same(true, $result instanceof \CodeIgniter\Database\ResultInterface, 'get returns a result');
        $this->same(true, $db->query('UPDATE slugs SET hits = 1') === true, 'a write query returns true');
        $this->same(true, $db->query('SELECT * FROM slugs') instanceof \CodeIgniter\Database\ResultInterface, 'a read query returns a result');
        $this->throws(DatabaseException::class, fn () => $db->table('slugs')->insert([]), 'insert of nothing');
        $this->throws(DatabaseException::class, fn () => $db->table('slugs')->update([]), 'update of nothing');
        $this->throws(DatabaseException::class, fn () => $db->table('slugs')->delete(), 'delete without where');
        $this->same(true, $db->table('slugs')->set('hits', 7)->update(), 'update without where is allowed on the builder');
        $this->same('7', $slugs->find(1)['hits'], 'and changed every row');
        $this->same(1, $db->table('slugs')->countAll(), 'the failed ones changed nothing');
        Model::record('done');
    }
}

#[Scenario]
final class InsertBatch extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $this->same(3, $db->table('slugs')->insertBatch([['slug' => 'a'], ['slug' => 'b'], ['slug' => 'c']]), 'insertBatch returns the count');
        $this->same(1, $db->insertID(), 'insertID is the first of the batch');
        $this->throws(DatabaseException::class, fn () => $db->table('slugs')->insertBatch([]), 'insertBatch of nothing');
        $this->throws(DatabaseException::class, fn () => $db->table('slugs')->insertBatch([['slug' => 'd'], ['slug' => 'a']]), 'a duplicate in a batch');
        $this->same(3, $db->table('slugs')->countAll(), 'the batch is all or nothing');
        $db->transStart();
        $this->same(-1, $db->table('slugs')->insertBatch([['slug' => 'e'], ['slug' => 'a']]), 'inside a transaction a failed batch returns what affectedRows() says of a failed query: -1');
        $db->transComplete();
        $this->same(3, $db->table('slugs')->countAll(), 'still three');
        Model::record('done');
    }
}

#[Scenario]
final class Increment extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        $slugs->insert(['slug' => 'a', 'hits' => 1]);
        $this->same(true, $db->table('slugs')->where('id', 1)->increment('hits'), 'increment returns true');
        $this->same('2', $slugs->find(1)['hits'], 'incremented');
        $db->table('slugs')->where('id', 1)->increment('hits', 5);
        $db->table('slugs')->where('id', 1)->decrement('hits', 3);
        $this->same('4', $slugs->find(1)['hits'], 'by amounts');
        $this->same(true, $db->table('slugs')->where('id', 99)->increment('hits'), 'increment of no row is true');
        $this->same(0, $db->affectedRows(), 'and changes nothing');
        $this->same(true, $db->table('slugs')->increment('hits'), 'increment without where touches every row');
        $this->same('5', $slugs->find(1)['hits'], 'incremented');
        Model::record('done');
    }
}

#[Scenario]
final class OptimisticCounter extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        // the pattern "update ... where hits = :old" and how many rows it reports
        $slugs->insert(['slug' => 'a', 'hits' => 0]);
        $take = function (int $seen) use ($db) {
            $db->table('slugs')->where('id', 1)->where('hits', $seen)->set('hits', $seen + 1)->update();

            return $db->affectedRows();
        };
        $this->same(1, $take(0), 'the first writer wins');
        $this->same(0, $take(0), 'the second one, who saw the same number, matches nothing');
        $this->same(1, $take(1), 'one that saw the new number wins');
        $this->same('2', $slugs->find(1)['hits'], 'two increments');
        $db->table('slugs')->where('id', 1)->set('hits', 'hits + 1', false)->update();
        $this->same(1, $db->affectedRows(), 'an expression');
        $db->table('slugs')->where('id', 1)->where('hits >=', 3)->set('hits', new RawSql('hits - 1'))->update();
        $this->same([1, '2'], [$db->affectedRows(), $slugs->find(1)['hits']], 'a guarded decrement');
        $db->table('slugs')->where('id', 1)->where('hits >=', 3)->set('hits', new RawSql('hits - 1'))->update();
        $this->same(0, $db->affectedRows(), 'refused by the guard');
        $this->same(true, $slugs->update(1, ['hits' => 2]), 'Model::update of the same value');
        $this->same(0, $slugs->affectedRows(), 'reports no row');
        Model::record('done');
    }
}

#[Scenario]
final class QueryBinds extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        $slugs->insert(['slug' => "O'Brien", 'hits' => 1]);
        $slugs->insert(['slug' => 'a\\b', 'hits' => 2]);
        $slugs->insert(['slug' => 'what? :x: ok', 'hits' => 3]);
        $this->same(1, $db->query('SELECT id FROM slugs WHERE slug = ?', ["O'Brien"])->getNumRows(), 'quote in a bind');
        $this->same(1, $db->query('SELECT id FROM slugs WHERE slug = ?', ['a\\b'])->getNumRows(), 'backslash in a bind');
        $this->same(1, $db->query('SELECT id FROM slugs WHERE slug = :s:', ['s' => 'what? :x: ok'])->getNumRows(), 'a bind that looks like a marker');
        $this->same(3, $db->query('SELECT id FROM slugs WHERE hits IN ?', [[1, 2, 3]])->getNumRows(), 'a list');
        $this->same(2, $db->query('SELECT id FROM slugs WHERE hits > ? AND hits < ?', [0, 3])->getNumRows() + 0, 'two binds');
        $this->same(0, $db->query('SELECT id FROM slugs WHERE slug = ?', [null])->getNumRows(), 'null is NULL, not an empty string');
        $this->same(1, $db->query('SELECT id FROM slugs WHERE hits = ?', [true])->getNumRows(), 'true is 1');
        $this->same("'O\\'Brien'", $db->escape("O'Brien"), 'escape');
        $this->same('1', (string) $db->escape(true), 'escape of true');
        $this->same('NULL', $db->escape(null), 'escape of null');
        $this->same('5', (string) $db->escape(5), 'escape of an int');
        Model::record('done');
    }
}

#[Scenario]
final class EscapeString extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $this->same("O\\'B", $db->escapeString("O'B"), 'escapeString');
        Model::record('done');
    }
}

#[Scenario]
final class ResultApi extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        $result = $db->query('SELECT * FROM slugs');
        $this->same(0, $result->getNumRows(), 'getNumRows of nothing');
        $this->same(null, $result->getRow(), 'getRow of nothing is null');
        $this->same(null, $result->getRowArray(), 'getRowArray of nothing is null');
        $this->same([], $result->getResultArray(), 'getResultArray of nothing');
        $this->same([], $result->getResult(), 'getResult of nothing');
        $this->same(null, $result->getFirstRow(), 'getFirstRow of nothing');
        $this->same(null, $result->getLastRow(), 'getLastRow of nothing');
        $slugs->insert(['slug' => 'a']);
        $slugs->insert(['slug' => 'b']);
        $result = $db->query('SELECT * FROM slugs ORDER BY id');
        $this->same('b', $result->getRow(1)->slug, 'getRow(1)');
        $this->same('b', $result->getRow(5)->slug, 'getRow(5) is the current row');
        $this->same('a', $result->getFirstRow()->slug, 'first');
        $this->same('b', $result->getLastRow('array')['slug'], 'last as an array');
        $this->same('a', $result->getRow('slug'), 'getRow by a column name');
        $this->same(['a', 'b'], array_column($result->getResult('array'), 'slug'), 'getResult(array)');
        $this->same(['stdClass', 2], [$result->getResult()[0]::class, count($result->getResultObject())], 'objects');
        Model::record('done');
    }
}

#[Scenario]
final class ResultFields extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        $slugs->insert(['slug' => 'a']);
        $result = $db->query('SELECT * FROM slugs');
        $this->same(['id', 'slug', 'hits'], $result->getFieldNames(), 'getFieldNames');
        $this->same(3, $result->getFieldCount(), 'getFieldCount');
        Model::record('done');
    }
}

#[Scenario]
final class DistinctOrderLimit extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        $slugs->insert(['slug' => 'b', 'hits' => 1]);
        $slugs->insert(['slug' => 'a', 'hits' => 1]);
        $slugs->insert(['slug' => 'c', 'hits' => 2]);
        $this->same(['a', 'b', 'c'], array_column($db->table('slugs')->orderBy('slug')->get()->getResultArray(), 'slug'), 'orderBy default');
        $this->same(['c', 'b', 'a'], array_column($db->table('slugs')->orderBy('slug', 'desc')->get()->getResultArray(), 'slug'), 'lowercase direction');
        $this->same(['c', 'a', 'b'], array_column($db->table('slugs')->orderBy('hits', 'DESC')->orderBy('slug')->get()->getResultArray(), 'slug'), 'two orders');
        $this->same(['b'], array_column($db->table('slugs')->orderBy('slug')->limit(1, 1)->get()->getResultArray(), 'slug'), 'limit and offset');
        $this->same(['b', 'c'], array_column($db->table('slugs')->orderBy('slug')->get(2, 1)->getResultArray(), 'slug'), 'get with limit and offset');
        $this->same(2, count($db->table('slugs')->select('hits')->distinct()->get()->getResultArray()), 'distinct');
        $this->same(['hits' => '1', 'n' => '2'], $db->table('slugs')->select('hits, COUNT(*) AS n')->groupBy('hits')->having('n >', 1)->get()->getRowArray(), 'group and having');
        $this->same(3, count($db->table('slugs')->limit(0)->get()->getResultArray()), 'limit(0) is no limit');
        Model::record('done');
    }
}

#[Scenario]
final class BuilderStateLeak extends BuilderCheck
{
    #[Process]
    public function run(): void
    {
        $slugs = model('SlugModel');
        $slugs->insert(['slug' => 'a']);
        $slugs->insert(['slug' => 'b']);
        $slugs->where('slug', 'b');
        $this->same(1, $slugs->countAllResults(false), 'countAllResults(false) keeps the condition');
        $this->same(['b'], array_column($slugs->findAll(), 'slug'), 'and findAll uses it');
        $this->same(2, count($slugs->findAll()), 'then it is gone');
        $slugs->where('slug', 'b');
        try { $slugs->insert(['nope' => 1]); } catch (\Throwable $e) {}
        $this->same(['b'], array_column($slugs->findAll(), 'slug'), 'a condition survives a call that threw');
        Model::record('done');
    }
}
