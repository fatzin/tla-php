<?php

declare(strict_types=1);

namespace Checks;

use Illuminate\Database\DatabaseTransactionsManager;
use TlaPhp\Php\Attribute\{Constraint, Ignore, Invariant, Values};

/**
 * The real DatabaseTransactionsManager with two connections, 'a' and 'b'. Connection::afterCommit()
 * (Concerns/ManagesTransactions.php:364) calls addCallback($callback) without its name.
 * Documented behavior: a callback registered through a connection with no open transaction runs at once.
 * Here: a callback registered through 'a' while only 'b' is in a transaction.
 */
final class TxManagerTwoConnections extends DatabaseTransactionsManager
{
    /** @var array<string, int> */
    private array $level = ['a' => 0, 'b' => 0];
    private int $next = 1;
    /** @var list<int> */
    private array $ran = [];
    /** @var list<int> callbacks that were registered through a connection with no open transaction */
    private array $mustHaveRunAtOnce = [];

    #[Ignore('driver')] public function begin($connection, $level) { parent::begin($connection, $level); }
    #[Ignore('driver')] public function commit($connection, $levelBeingCommitted, $newTransactionLevel) { return parent::commit($connection, $levelBeingCommitted, $newTransactionLevel); }
    #[Ignore('driver')] public function rollback($connection, $newTransactionLevel) { parent::rollback($connection, $newTransactionLevel); }
    #[Ignore('driver')] public function addCallback($callback) { parent::addCallback($callback); }
    #[Ignore('driver')] public function addCallbackForRollback($callback) { parent::addCallbackForRollback($callback); }
    #[Ignore('driver')] public function stageTransactions($connection, $levelBeingCommitted) { parent::stageTransactions($connection, $levelBeingCommitted); }

    public function open(#[Values('a', 'b')] string $c): void
    {
        $this->level[$c]++;
        $this->begin($c, $this->level[$c]);
    }

    public function close(#[Values('a', 'b')] string $c): void
    {
        if ($this->level[$c] === 0) {
            return;
        }
        [$being, $this->level[$c]] = [$this->level[$c], max(0, $this->level[$c] - 1)];
        $this->commit($c, $being, $this->level[$c]);
    }

    public function abort(#[Values('a', 'b')] string $c): void
    {
        if ($this->level[$c] === 0) {
            return;
        }
        $this->level[$c]--;
        $this->rollback($c, $this->level[$c]);
    }

    /** DB::connection($c)->afterCommit(fn) */
    public function afterCommitOn(#[Values('a', 'b')] string $c): void
    {
        $id = $this->next++;
        $this->addCallback(function () use ($id) { $this->ran[] = $id; });
        if ($this->level[$c] === 0) {
            $this->mustHaveRunAtOnce[] = $id;
        }
    }

    #[Constraint]
    public function small(): bool
    {
        return $this->next <= 2 && $this->level['a'] <= 1 && $this->level['b'] <= 1;
    }

    #[Invariant]
    public function aCallbackOfAnIdleConnectionRunsAtOnce(): bool
    {
        foreach ($this->mustHaveRunAtOnce as $id) {
            if (!in_array($id, $this->ran, true)) {
                return false;
            }
        }
        return true;
    }
}
