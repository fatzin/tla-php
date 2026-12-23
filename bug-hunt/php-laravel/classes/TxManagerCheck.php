<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Database\DatabaseTransactionsManager;
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Range};

/**
 * The real DatabaseTransactionsManager, driven the way Connection drives it
 * (Concerns/ManagesTransactions.php: beginTransaction, commit, rollBack), with one connection.
 * `$model` is a plain stack of frames, written from the documentation:
 * an afterCommit callback runs once, when the outermost transaction commits, and never if
 * a transaction that contains it rolled back; an afterRollBack callback runs when that
 * transaction (or one that contains it) rolls back; outside a transaction a callback runs at once.
 */
class TxManagerCheck extends DatabaseTransactionsManager
{
    protected int $level = 0;
    protected int $next = 1;
    /** @var list<int> ids of afterCommit callbacks that ran, in order */
    protected array $ran = [];
    /** @var list<int> ids of afterRollBack callbacks that ran, in order */
    protected array $undone = [];
    /** @var list<list<int>> the model: for each open transaction, the callbacks registered in it or below */
    protected array $frames = [];
    /** @var list<int> the model: callbacks that must have run */
    protected array $mustRun = [];
    /** @var list<int> the model: rollback callbacks that must have run */
    protected array $mustUndo = [];

    #[Ignore('only called by the driver')]
    public function begin($connection, $level)
    {
        parent::begin($connection, $level);
    }

    #[Ignore('only called by the driver')]
    public function commit($connection, $levelBeingCommitted, $newTransactionLevel)
    {
        return parent::commit($connection, $levelBeingCommitted, $newTransactionLevel);
    }

    #[Ignore('only called by the driver')]
    public function rollback($connection, $newTransactionLevel)
    {
        parent::rollback($connection, $newTransactionLevel);
    }

    #[Ignore('only called by the driver')]
    public function addCallback($callback)
    {
        parent::addCallback($callback);
    }

    #[Ignore('only called by the driver')]
    public function addCallbackForRollback($callback)
    {
        parent::addCallbackForRollback($callback);
    }

    #[Ignore('only called by the driver')]
    public function stageTransactions($connection, $levelBeingCommitted)
    {
        parent::stageTransactions($connection, $levelBeingCommitted);
    }

    /** Connection::beginTransaction() */
    public function open(): void
    {
        $this->level++;
        $this->begin('c', $this->level);
        $this->frames[] = [];
    }

    /** Connection::commit() */
    public function close(): void
    {
        if ($this->level === 0) {
            return;
        }
        [$levelBeingCommitted, $this->level] = [$this->level, max(0, $this->level - 1)];
        $this->commit('c', $levelBeingCommitted, $this->level);
        $top = array_pop($this->frames);
        if ($this->level === 0) {
            foreach ($top as $id) {
                if ($id > 0) {
                    $this->mustRun[] = $id;
                }
            }
        } else {
            foreach ($top as $id) {
                $this->frames[$this->level - 1][] = $id;
            }
        }
    }

    /** Connection::rollBack(): to the level below, or to $toLevel */
    public function abort(#[Range(-1, 2)] int $toLevel): void
    {
        $toLevel = $toLevel < 0 ? $this->level - 1 : $toLevel;
        if ($toLevel < 0 || $toLevel >= $this->level) {
            return;
        }
        $this->level = $toLevel;
        $this->rollback('c', $this->level);
        while (count($this->frames) > $toLevel) {
            $top = array_pop($this->frames);
            foreach ($top as $id) {
                if ($id < 0) {
                    $this->mustUndo[] = -$id;
                }
            }
        }
    }

    /** Connection::afterCommit() and afterRollBack(), with a callback that knows its id */
    public function register(bool $forRollback = false): void
    {
        $id = $this->next++;
        if ($forRollback) {
            $this->addCallbackForRollback(function () use ($id) { $this->undone[] = $id; });
            if ($this->level > 0) {
                $this->frames[$this->level - 1][] = -$id;
            }
            return;
        }
        $this->addCallback(function () use ($id) { $this->ran[] = $id; });
        if ($this->level === 0) {
            $this->mustRun[] = $id;
        } else {
            $this->frames[$this->level - 1][] = $id;
        }
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->next <= 3 && count($this->frames) <= 3 && $this->getCommittedTransactions()->count() <= 2;
    }

    #[Invariant]
    public function everyCallbackRunsOnceAndOnlyWhenItShould(): bool
    {
        $sorted = $this->ran;
        sort($sorted);
        $must = $this->mustRun;
        sort($must);
        $undone = $this->undone;
        sort($undone);
        $mustUndo = $this->mustUndo;
        sort($mustUndo);
        return $sorted === $must && $undone === $mustUndo;
    }

    #[Invariant]
    public function nothingIsLeftWhenNoTransactionIsOpen(): bool
    {
        return $this->level > 0
            || ($this->getPendingTransactions()->count() === 0 && $this->getCommittedTransactions()->count() === 0
                && ($this->currentTransaction['c'] ?? null) === null);
    }

    #[Invariant]
    public function oneRecordPerOpenTransaction(): bool
    {
        return $this->getPendingTransactions()->count() === $this->level
            && (($this->currentTransaction['c'] ?? null)?->level ?? 0) === $this->level;
    }
}
