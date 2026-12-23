<?php

declare(strict_types=1);

namespace Shop;

use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Where;

/** The orders. One that is cancelled stays, with the time. */
class OrdersTable
{
    private readonly Sql $sql;

    public function __construct(private readonly AdapterInterface $db, private readonly ReportCache $cache)
    {
        $this->sql = new Sql($db);
    }

    /** @return array{orders: list<array<string, mixed>>, total: int, pages: int} */
    public function page(int $page, ?string $state, int $size = 2): array
    {
        $select = $this->sql->select(['o' => 'orders'])->columns(['id', 'state', 'total', 'version'])->join(['u' => 'users'], 'u.id = o.user_id', ['customer' => 'name'])
            ->where(static function (Where $where) use ($state): void {
                $where->isNull('o.deleted_at');
                if ($state !== null) {
                    $where->equalTo('o.state', $state);
                }
            });
        $count = clone $select;
        $total = (int) $this->run($count->columns(['count' => new Expression('COUNT(*)')])->reset(Select::JOINS))[0]['count'];
        $orders = $this->run($select->order('o.id DESC')->limit($size)->offset(($page - 1) * $size));
        return ['orders' => $this->withLines($orders), 'total' => $total, 'pages' => (int) ceil($total / $size)];
    }

    public function find(int $id): ?array
    {
        $order = $this->run($this->sql->select('orders')->columns(['id', 'state', 'total', 'version'])->where(['id' => $id, 'deleted_at' => null]))[0] ?? null;
        return $order === null ? null : $this->withLines([$order])[0];
    }

    /** What is in all of them, in one query. */
    private function withLines(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $lines = [];
        foreach ($this->run($this->sql->select(['l' => 'order_lines'])->columns(['order_id', 'product_id', 'amount'])->join(['p' => 'products'], 'p.id = l.product_id', ['name'], Select::JOIN_LEFT)->where(['l.order_id' => array_column($orders, 'id')])->order('l.id')) as $line) {
            $lines[$line['order_id']][] = ['product' => (int) $line['product_id'], 'name' => $line['name'], 'amount' => (int) $line['amount']];
        }
        return array_map(static fn (array $order) => $order + ['lines' => $lines[$order['id']] ?? []], $orders);
    }

    private function run(Select $select): array
    {
        return (new ResultSet(ResultSet::TYPE_ARRAY))->initialize($this->sql->prepareStatementForSqlObject($select)->execute())->toArray();
    }

    /** Laminas counts the transactions inside of another one, and only the last commit() is one. */
    public function atomic(callable $do): mixed
    {
        $connection = $this->db->getDriver()->getConnection();
        $connection->beginTransaction();
        try {
            $result = $do();
            $connection->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollback();
            }
            throw $error;
        }
    }

    public function add(int $user, array $lines): int
    {
        return $this->atomic(function () use ($user, $lines): int {
            $this->sql->prepareStatementForSqlObject($this->sql->insert('orders')->values(['user_id' => $user, 'created_at' => date('Y-m-d H:i:s')]))->execute();
            $id = (int) $this->db->getDriver()->getLastGeneratedValue();
            $total = array_sum(array_map(fn (array $line) => $this->atomic(fn () => $this->addLine($id, $line['product_id'], $line['amount'])), $lines));
            $this->sql->prepareStatementForSqlObject($this->sql->update('orders')->set(['total' => $total])->where(['id' => $id]))->execute();
            return $id;
        });
    }

    private function addLine(int $order, int $product, int $amount): float
    {
        $take = $this->sql->update('products')->set(['stock' => new Expression('stock - ?', [$amount])])->where(['id' => $product, 'stock >= ?' => $amount]);
        if ($this->sql->prepareStatementForSqlObject($take)->execute()->getAffectedRows() === 0) {
            throw new SoldOut("Product {$product} is sold out");
        }
        $price = $this->run($this->sql->select('products')->columns(['price'])->where(['id' => $product]))[0]['price'];
        $this->sql->prepareStatementForSqlObject($this->sql->insert('order_lines')->columns(['order_id', 'product_id', 'amount', 'price'])->values([$order, $product, $amount, $price]))->execute();
        return $price * $amount;
    }

    public function save(int $id, array $values, array $where = []): int
    {
        $update = $this->sql->update()->table('orders')->set($values + ['updated_at' => new Expression('NOW()')])->where(['id' => $id] + $where);
        return $this->sql->prepareStatementForSqlObject($update)->execute()->getAffectedRows();
    }

    public function cancel(array $order): void
    {
        $this->atomic(function () use ($order): void {
            $this->save((int) $order['id'], ['deleted_at' => new Expression('NOW()')]);
            foreach ($order['lines'] as $line) {
                $this->db->query('UPDATE products SET stock = stock + ? WHERE id = ?', [$line['amount'], $line['product']]);
            }
        });
        $this->cache->forget();
    }

    /** Whether it was there: who comes second waits here. */
    public function cancelSafely(int $id): bool
    {
        return $this->atomic(function () use ($id): bool {
            $isThere = count($this->db->query('SELECT id FROM orders WHERE id = :id AND deleted_at IS NULL FOR UPDATE', ['id' => $id])) === 1;
            $isThere && $this->cancel($this->find($id));
            return $isThere;
        });
    }

    /** @return list<int> */
    public function findOpen(string $before): array
    {
        $select = $this->sql->select('orders')->columns(['id'])->order('id');
        $select->where->equalTo('state', 'open')->isNull('deleted_at')->lessThan('created_at', $before);
        return array_map(intval(...), array_column($this->run($select), 'id'));
    }

    public function count(): array
    {
        $paid = $this->db->query("SELECT SUM(total) AS paid FROM orders WHERE state = 'paid' AND deleted_at IS NULL", [])->current();
        $products = $this->run($this->sql->select('products')->columns(['in_stock' => new Expression('SUM(stock)'), 'kinds' => new Expression('COUNT(*)')]));
        return ['paid' => (float) $paid->paid] + array_map(intval(...), $products[0]);
    }
}
