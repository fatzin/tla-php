<?php

namespace Auction\Model;

use Laminas\Db\TableGateway\TableGatewayInterface;
use RuntimeException;

class LotTable
{
    private $tableGateway;

    public function __construct(TableGatewayInterface $tableGateway)
    {
        $this->tableGateway = $tableGateway;
    }

    public function getLot(int $id): Lot
    {
        $row = $this->tableGateway->select(['id' => $id])->current();
        if (!$row) {
            throw new RuntimeException(sprintf('Could not find row with identifier %d', $id));
        }

        return $row;
    }

    public function saveLot(Lot $lot): void
    {
        $data = ['title' => $lot->title, 'highest' => $lot->highest, 'winner' => $lot->winner];
        $id = (int) $lot->id;
        if ($id === 0) {
            $this->tableGateway->insert($data);

            return;
        }
        $this->tableGateway->update($data, ['id' => $id]);
    }

    public function raise(int $id, int $amount, string $bidder): bool
    {
        return $this->tableGateway->update(['highest' => $amount, 'winner' => $bidder], ['id' => $id, 'highest < ?' => $amount]) === 1;
    }
}
