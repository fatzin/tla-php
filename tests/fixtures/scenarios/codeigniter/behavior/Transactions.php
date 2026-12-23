<?php

namespace Behavior;

use CodeIgniter\Database\Exceptions\DatabaseException;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

/** transStart, transComplete, transStatus, nesting, test mode, transException, a group left open. One scenario for each, as the real CodeIgniter 4.7.7 answers it (all of them also run there). */
abstract class TransactionsCheck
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
final class TransBasic extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $shows = model('ShowModel');
        // transStart / transComplete / transRollback / transCommit: what they return, and what is left
        $this->same(true, $db->transStart(), 'transStart returns true');
        $shows->insert(['title' => 'A', 'seats_left' => 1]);
        $this->same(true, $db->transStatus(), 'status is true');
        $this->same(true, $db->transComplete(), 'transComplete returns true');
        $this->same(1, $shows->countAllResults(), 'committed');
        $db->transStart();
        $shows->insert(['title' => 'B', 'seats_left' => 1]);
        $this->same(true, $db->transRollback(), 'transRollback returns true');
        $this->same(1, $shows->countAllResults(), 'rolled back');
        $this->same(false, $db->transCommit(), 'transCommit without a transaction is false');
        $this->same(false, $db->transRollback(), 'transRollback without a transaction is false');
        $this->same(false, $db->transComplete(), 'transComplete without a transaction');
        $this->same(true, $db->transStatus(), 'status is still true');
        $this->same(true, $db->transBegin(), 'transBegin returns true');
        $shows->insert(['title' => 'C', 'seats_left' => 1]);
        $this->same(true, $db->transCommit(), 'transCommit returns true');
        $this->same(2, $shows->countAllResults(), 'committed by hand');
        Model::record('done');
    }
}

#[Scenario]
final class TransFailedQueryStrict extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // a failed query inside a transaction: false, no exception; the whole group is undone; strict mode spoils the next group
        $db->transStart();
        $this->same(true, $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']), 'insert in a transaction returns true');
        $this->same(false, $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'b']), 'duplicate returns false');
        $this->same(false, $db->transStatus(), 'status is false');
        $this->same(false, $db->transComplete(), 'transComplete is false');
        $this->same(0, $db->table('redeemed_vouchers')->countAll(), 'the first insert is gone too');
        $this->same(false, $db->transStatus(), 'status is still false (strict)');
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'B', 'email' => 'b']);
        $this->same(false, $db->transComplete(), 'the next group fails in strict mode');
        $this->same(0, $db->table('redeemed_vouchers')->countAll(), 'and is undone');
        $db->resetTransStatus();
        $this->same(true, $db->transStatus(), 'resetTransStatus');
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'C', 'email' => 'c']);
        $this->same(true, $db->transComplete(), 'after the reset a group works');
        $this->same(1, $db->table('redeemed_vouchers')->countAll(), 'and commits');
        Model::record('done');
    }
}

#[Scenario]
final class TransNonstrict extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // transStrict(false): a failed group does not spoil the next one
        $db->transStrict(false);
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'b']);
        $this->same(false, $db->transComplete(), 'the failed group');
        $this->same(true, $db->transStatus(), 'status is reset');
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'B', 'email' => 'b']);
        $this->same(true, $db->transComplete(), 'the next group works');
        $this->same(1, $db->table('redeemed_vouchers')->countAll(), 'only the second group is there');
        Model::record('done');
    }
}

#[Scenario]
final class TransNestedFailure extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // nested groups: only the outermost one commits; a failure inside marks the whole thing
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'dup']);
        $this->same(false, $db->transComplete(), 'the inner complete reports the failure');
        $this->same(false, $db->transStatus(), 'status is false');
        $this->same(false, $db->transComplete(), 'the outer complete');
        $this->same(0, $db->table('redeemed_vouchers')->countAll(), 'nothing was committed');
        $db->resetTransStatus();
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'X', 'email' => 'x']);
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'Y', 'email' => 'y']);
        $this->same(true, $db->transComplete(), 'inner complete');
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'both rows are visible inside');
        $this->same(true, $db->transComplete(), 'outer complete');
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'both committed');
        Model::record('done');
    }
}

#[Scenario]
final class TransInnerRollback extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // an inner transRollback() rolls nothing back by itself; transStatus stays true
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'B', 'email' => 'b']);
        $this->same(true, $db->transRollback(), 'inner rollback returns true');
        $this->same(true, $db->transStatus(), 'status is true');
        $this->same(true, $db->transComplete(), 'outer complete commits');
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'both rows are there');
        // an outer transRollback undoes both groups, and one more call finds nothing open
        $db->transStart();
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'C', 'email' => 'c']);
        $db->transRollback();
        $db->transRollback();
        $this->same(2, $db->table('redeemed_vouchers')->countAll(), 'rolled back by the outer');
        $this->same(false, $db->transRollback(), 'nothing is open');
        Model::record('done');
    }
}

#[Scenario]
final class TransTestMode extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // transStart(true): a test run, always rolled back
        $this->same(true, $db->transStart(true), 'transStart in test mode');
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $this->same(true, $db->transStatus(), 'status is true');
        $this->same(false, $db->transComplete(), 'transComplete is false in test mode');
        $this->same(0, $db->table('redeemed_vouchers')->countAll(), 'rolled back');
        $this->same(true, $db->transStatus(), 'status is still true');
        Model::record('done');
    }
}

#[Scenario]
final class TransOff extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // transOff(): groups do nothing and queries commit at once
        $db->transOff();
        $this->same(false, $db->transStart(), 'transStart is false');
        $this->same(false, $db->transBegin(), 'transBegin is false');
        $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
        $this->same(false, $db->transComplete(), 'transComplete is false');
        $this->same(false, $db->transRollback(), 'transRollback is false');
        $this->same(1, $db->table('redeemed_vouchers')->countAll(), 'the row is committed');
        $this->throws(DatabaseException::class, fn () => $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'b']), 'an error is an exception when no transaction is open');
        Model::record('done');
    }
}

#[Scenario]
final class TransExceptionState extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        // transException(true): the error is thrown, the group is undone, nothing stays open
        $db->transException(true);
        $error = $this->throws(DatabaseException::class, function () use ($db) {
            $db->transStart();
            $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'a']);
            $db->table('redeemed_vouchers')->insert(['code' => 'A', 'email' => 'b']);
        }, 'thrown');
        $this->same(0, $db->table('redeemed_vouchers')->countAll(), 'the first insert is gone');
        $this->same(false, $db->transStatus(), 'status is false after the throw');
        $this->same(false, $db->transRollback(), 'nothing is open any more');
        $db->resetTransStatus();
        $db->transException(false);
        $db->transStart();
        $db->table('redeemed_vouchers')->insert(['code' => 'B', 'email' => 'b']);
        $this->same(true, $db->transComplete(), 'works again');
        $this->same(1, $db->table('redeemed_vouchers')->countAll(), 'committed');
        Model::record('done');
    }
}

#[Scenario]
final class TransLeftOpen extends TransactionsCheck
{
    #[Process]
    public function run(): void
    {
        $db = db_connect();
        $slugs = model('SlugModel');
        // an exception of the application between transStart and transComplete leaves the group open: the next one nests inside it
        try {
            $db->transStart();
            $slugs->insert(['slug' => 'a']);
            throw new \RuntimeException('boom');
        } catch (\RuntimeException $e) {
        }
        $this->same(true, $db->transStart(), 'the next transStart is nested');
        $slugs->insert(['slug' => 'b']);
        $this->same(true, $db->transComplete(), 'its complete only closes the inner one');
        $this->same(true, $db->transRollback(), 'something is still open');
        $this->same(0, $slugs->countAllResults(), 'and rolling back takes both rows');
        $this->same(false, $db->transRollback(), 'now nothing is open');
        Model::record('done');
    }
}
