<?php

namespace Behavior;

use App\Entities\Ticket;
use CodeIgniter\Database\Exceptions\DataException;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\RawSql;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** What a failed statement says: exceptions, codes, error(), affectedRows(), and what the server refuses. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class ErrorsCheck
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
final class ErrorInfo extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // the exception and error() of a unique violation
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $error = $this->throws(DatabaseException::class, fn () => $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'b']), 'duplicate outside a transaction');
        $this->same(1062, $error->getCode(), 'code of the exception');
        $this->same(true, str_contains($error->getMessage(), 'Duplicate entry'), 'message mentions the duplicate');
        $this->same(true, $error->getPrevious() !== null, 'there is a previous exception');
        $this->same(1062, $db->error()['code'], 'error() code');
        $this->same(true, str_contains($db->error()['message'], "Duplicate entry 'A'"), 'error() message');
        $db->table('redeemed_vouchers')->countAll();
        $this->same(0, $db->error()['code'], 'error() is cleared by the next query');
        $this->throws(DatabaseException::class, fn () => $db->query('SELECT nothing FROM nowhere'), 'a missing table');
        Model::record('done');
    }
}

#[Scenario]
final class TableExists extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $this->same(true, $db->tableExists('redeemed_vouchers'), 'tableExists');
        $this->same(false, $db->tableExists('nowhere'), 'tableExists of a missing table');
        $this->same(true, $db->fieldExists('code', 'redeemed_vouchers'), 'fieldExists');
        Model::record('done');
    }
}

#[Scenario]
final class DbdebugFalse extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        // a connection with DBDebug = false: queries return false instead of throwing, also outside a transaction
        $config = config('Database')->default;
        $config['DBDebug'] = false;
        $quiet = db_connect($config, false);
        $quiet->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $this->same(false, $quiet->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'b']), 'duplicate returns false');
        $this->same(false, $quiet->query('SELECT * FROM nowhere'), 'a missing table returns false');
        $this->same(1, $quiet->table('redeemed_vouchers')->countAll(), 'the table has one row');
        Model::record('done');
    }
}

#[Scenario]
final class AffectedRows extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        // affectedRows(): the rows that CHANGED in MySQL (not those that matched)
        $slugs->insert(['slug' => 'a', 'hits' => 1]);
        $slugs->insert(['slug' => 'b', 'hits' => 1]);
        $db->table('slugs')->where('slug', 'a')->update(['hits' => 5]);
        $this->same(1, $db->affectedRows(), 'a changed row');
        $db->table('slugs')->where('slug', 'a')->update(['hits' => 5]);
        $this->same(0, $db->affectedRows(), 'the same value again: matched but not changed');
        $db->table('slugs')->where('slug', 'zzz')->update(['hits' => 5]);
        $this->same(0, $db->affectedRows(), 'no row matches');
        $db->table('slugs')->update(['hits' => 7], ['hits >' => 0]);
        $this->same(2, $db->affectedRows(), 'two rows changed');
        $db->table('slugs')->where('hits', 7)->set('hits', new RawSql('hits'))->update();
        $this->same(0, $db->affectedRows(), 'an expression that gives the same value');
        $db->table('slugs')->where('slug', 'a')->delete();
        $this->same(1, $db->affectedRows(), 'delete');
        $db->table('slugs')->where('slug', 'a')->delete();
        $this->same(0, $db->affectedRows(), 'delete of nothing');
        $db->table('slugs')->insertBatch([['slug' => 'c'], ['slug' => 'd'], ['slug' => 'e']]);
        $this->same(3, $db->affectedRows(), 'insertBatch');
        $db->table('slugs')->insert(['slug' => 'f']);
        $this->same(1, $db->affectedRows(), 'insert');
        Model::record('done');
    }
}

#[Scenario]
final class ModelUpdateDeleteReturns extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $slugs = model('SlugModel');
        // what Model::update()/delete()/insert() return, also for rows that are not there
        $slugs->insert(['slug' => 'a', 'hits' => 1]);
        $this->same(true, $slugs->update(1, ['hits' => 2]), 'update returns true');
        $this->same(true, $slugs->update(99, ['hits' => 2]), 'update of a missing row returns true');
        $this->same(0, $slugs->affectedRows(), 'and changed nothing');
        $this->same(true, $slugs->update(1, ['hits' => 2]), 'update with the same value');
        $this->same(0, $slugs->affectedRows(), 'affectedRows of the same value');
        $result = $slugs->delete(99);
        $this->same(true, (bool) $result, 'delete of a missing row');
        $this->same(0, $slugs->affectedRows(), 'nothing deleted');
        $this->same(2, $slugs->insert(['slug' => 'b']), 'insert returns the id');
        $this->same(true, $slugs->insert(['slug' => 'c'], false), 'insert without the id returns true');
        $this->same(3, $slugs->getInsertID(), 'getInsertID');
        $this->same(true, (bool) $slugs->delete(1), 'delete');
        $this->same(2, $slugs->countAllResults(), 'two are left');
        $this->same(true, (bool) $slugs->delete([2, 3]), 'delete a list');
        $this->same(0, $slugs->countAllResults(), 'none');
        Model::record('done');
    }
}

#[Scenario]
final class InsertFailure extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        // Model::insert() on a unique violation: an exception outside a transaction, false inside one; and the id that is reported
        $this->same(1, $slugs->insert(['slug' => 'a']), 'first');
        $this->throws(DatabaseException::class, fn () => $slugs->insert(['slug' => 'a']), 'duplicate outside a transaction');
        $db->transStart();
        $this->same(false, $slugs->insert(['slug' => 'a']), 'duplicate inside a transaction returns false');
        $this->same(false, $db->transStatus(), 'status');
        $db->transComplete();
        $this->same(1, $slugs->countAllResults(), 'one row');
        $this->same(0, $slugs->errors() === [] ? 0 : 1, 'errors() holds no validation errors');
        $this->same(false, $slugs->update(1, ['slug' => 'b']) === false, 'update works');
        Model::record('done');
    }
}

#[Scenario]
final class EmptyData extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $slugs = model('SlugModel');
        // empty data, and what is silently dropped
        $this->throws(DataException::class, fn () => $slugs->insert([]), 'insert nothing');
        $this->throws(DataException::class, fn () => $slugs->insert(['nope' => 1]), 'insert only unknown fields');
        $this->same(1, $slugs->insert(['slug' => 'a', 'nope' => 1]), 'unknown fields are dropped');
        $this->throws(DataException::class, fn () => $slugs->update(1, []), 'update nothing');
        $this->throws(DataException::class, fn () => $slugs->update(1, ['nope' => 1]), 'update only unknown fields');
        $this->same(true, $slugs->protect(false)->update(1, ['hits' => 3]), 'protect(false)');
        $this->same('3', $slugs->find(1)['hits'], 'written');
        $this->throws(DatabaseException::class, fn () => $slugs->protect(false)->insert(['slug' => 'z', 'nope' => 1]), 'protect(false) lets an unknown column reach the database');
        Model::record('done');
    }
}

#[Scenario]
final class DataTooLong extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $slugs = model('SlugModel');
        // MySQL in strict mode refuses text that is longer than the column (the stand-in's tables do not have lengths)
        $error = $this->throws(DatabaseException::class, fn () => $slugs->insert(['slug' => str_repeat('x', 51)]), 'a slug of 51 characters in a column of 50');
        $this->same(1406, $error->getCode(), 'code 1406');
        $this->same(0, $slugs->countAllResults(), 'nothing was written');
        $this->same(1, $slugs->insert(['slug' => str_repeat('x', 50)]), 'exactly 50 fits');
        Model::record('done');
    }
}

#[Scenario]
final class NotNullAndForeignKey extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        $shows->insert(['title' => 'S', 'seats_left' => 1]);
        $error = $this->throws(DatabaseException::class, fn () => $db->table('tickets')->insert(['show_id' => 99, 'email' => 'a', 'quantity' => 1]), 'a ticket of a show that does not exist');
        $this->same(1452, $error->getCode(), 'foreign key: 1452');
        $error = $this->throws(DatabaseException::class, fn () => $db->table('tickets')->insert(['show_id' => 1, 'email' => null, 'quantity' => 1]), 'null in a NOT NULL column');
        $this->same(1048, $error->getCode(), 'not null: 1048');
        $error = $this->throws(DatabaseException::class, fn () => $db->table('tickets')->insert(['show_id' => 1, 'quantity' => 1]), 'a NOT NULL column without a default is left out');
        $this->same(1364, $error->getCode(), 'no default: 1364');
        Model::record('done');
    }
}

#[Scenario]
final class Cascade extends ErrorsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        $tickets = model('TicketModel');
        $shows->insert(['title' => 'S', 'seats_left' => 2]);
        $tickets->insert(new Ticket(['show_id' => 1, 'email' => 'a@b.c', 'quantity' => 1]));
        $shows->delete(1);
        $this->same(1, $db->table('tickets')->countAll(), 'a soft delete leaves the tickets');
        $shows->delete(1, true);
        $this->same(0, $db->table('tickets')->countAll(), 'a purge cascades to the tickets');
        $this->same(0, $db->table('shows')->countAll(), 'and the show is gone');
        Model::record('done');
    }
}
