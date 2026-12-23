<?php

namespace Auction\Service;

use Auction\Model\LotTable;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Sql\Sql;

class BidService
{
    public function __construct(private LotTable $lots, private AdapterInterface $adapter)
    {
    }

    /** A lower bid that read the lot earlier writes over a higher one. */
    public function bid(int $lotId, string $bidder, int $amount): bool
    {
        $connection = $this->adapter->getDriver()->getConnection();
        $connection->beginTransaction();
        try {
            $lot = $this->lots->getLot($lotId);
            if ($amount <= $lot->highest) {
                $connection->rollback();

                return false;
            }
            $lot->highest = $amount;
            $lot->winner = $bidder;
            $this->lots->saveLot($lot);
            $this->record($lotId, $bidder, $amount);
            $connection->commit();

            return true;
        } catch (\Throwable $error) {
            $connection->rollback();
            throw $error;
        }
    }

    /** The update only goes through if the bid is still the highest. */
    public function bidSafely(int $lotId, string $bidder, int $amount): bool
    {
        $connection = $this->adapter->getDriver()->getConnection();
        $connection->beginTransaction();
        if (!$this->lots->raise($lotId, $amount, $bidder)) {
            $connection->rollback();

            return false;
        }
        $this->record($lotId, $bidder, $amount);
        $connection->commit();

        return true;
    }

    private function record(int $lotId, string $bidder, int $amount): void
    {
        $sql = new Sql($this->adapter);
        $insert = $sql->insert('bids')->values(['lot_id' => $lotId, 'bidder' => $bidder, 'amount' => $amount]);
        $sql->prepareStatementForSqlObject($insert)->execute();
    }
}
