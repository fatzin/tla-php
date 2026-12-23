<?php

declare(strict_types=1);

namespace App\Shop;

use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Query\QueryInterface;

/** The orders. One that is cancelled stays, with the time. */
final readonly class OrderRepository
{
    public function __construct(private ConnectionInterface $db, private ReportCache $cache)
    {
    }

    private function query(): QueryInterface
    {
        return (new Query($this->db))->from(['o' => 'orders'])->where(['o.deleted_at' => null]);
    }

    /** @return array{orders: list<array<string, mixed>>, total: int, pages: int} */
    public function page(int $page, ?string $state, int $size = 2): array
    {
        $query = $this->query()->andFilterWhere(['o.state' => $state]);
        $total = (int) (clone $query)->select(new Expression('COUNT(*)'))->scalar();
        $orders = $query->select(['o.id', 'o.state', 'o.total', 'o.version', 'customer' => 'u.name'])->innerJoin(['u' => 'users'], 'u.id = o.user_id')
            ->orderBy(['o.id' => SORT_DESC])->limit($size)->offset(($page - 1) * $size)->withTypecasting()->all();
        return ['orders' => $this->withLines($orders), 'total' => $total, 'pages' => (int) ceil($total / $size)];
    }

    public function find(int $id): ?array
    {
        $order = $this->query()->select(['id', 'state', 'total', 'version'])->andWhere(['id' => $id])->withTypecasting()->one();
        return $order === null ? null : $this->withLines([$order])[0];
    }

    /** What is in all of them, in one query. */
    private function withLines(array $orders): array
    {
        $lines = [];
        foreach ((new Query($this->db))->select(['l.order_id', 'l.product_id', 'p.name', 'l.amount'])->from(['l' => 'order_lines'])->leftJoin(['p' => 'products'], 'p.id = l.product_id')->where(['l.order_id' => array_column($orders, 'id')])->orderBy('l.id')->each() as $line) {
            $lines[(int) $line['order_id']][] = ['product' => (int) $line['product_id'], 'name' => $line['name'], 'amount' => (int) $line['amount']];
        }
        return array_map(static fn (array $order) => $order + ['lines' => $lines[$order['id']] ?? []], $orders);
    }

    public function add(int $user, array $lines): int
    {
        return $this->db->transaction(function (ConnectionInterface $db) use ($user, $lines): int {
            $db->createCommand()->insert('orders', ['user_id' => $user, 'created_at' => date('Y-m-d H:i:s')])->execute();
            $id = (int) $db->getLastInsertId();
            $total = array_sum(array_map(fn (array $line) => $db->transaction(fn () => $this->addLine($id, $line['product_id'], $line['amount'])), $lines));
            $db->createCommand()->update('orders', ['total' => $total], ['id' => $id])->execute();
            return $id;
        });
    }

    private function addLine(int $order, int $product, int $amount): float
    {
        $taken = $this->db->createCommand()->update('products', ['stock' => new Expression('[[stock]] - :amount', [':amount' => $amount])], ['and', ['id' => $product], ['>=', 'stock', $amount]])->execute();
        if ($taken === 0) {
            throw new SoldOut("Product {$product} is sold out");
        }
        $price = (float) (new Query($this->db))->select('price')->from('products')->where(['id' => $product])->scalar();
        $this->db->createCommand()->insertBatch('order_lines', [[$order, $product, $amount, $price]], ['order_id', 'product_id', 'amount', 'price'])->execute();
        return $price * $amount;
    }

    public function save(int $id, array $values, array $where = []): int
    {
        return $this->db->createCommand()->update('orders', $values + ['updated_at' => new Expression('NOW()')], ['id' => $id] + $where)->execute();
    }

    public function cancel(array $order): void
    {
        $this->db->transaction(function (ConnectionInterface $db) use ($order): void {
            $this->save($order['id'], ['deleted_at' => new Expression('NOW()')]);
            foreach ($order['lines'] as $line) {
                $db->createCommand('UPDATE {{products}} SET [[stock]] = [[stock]] + :amount WHERE [[id]] = :id')->bindValues([':amount' => $line['amount'], ':id' => $line['product']])->execute();
            }
        });
        $this->cache->forget();
    }

    /** Whether it was there: who comes second waits here. */
    public function cancelSafely(int $id): bool
    {
        return $this->db->transaction(function () use ($id): bool {
            $isThere = $this->query()->select('id')->andWhere(['id' => $id])->for('update')->one() !== null;
            $isThere && $this->cancel($this->find($id));
            return $isThere;
        });
    }

    /** @return list<int> */
    public function findOpen(string $before): array
    {
        return array_map(intval(...), $this->query()->select('id')->andWhere(['and', ['state' => 'open'], ['<', 'created_at', $before]])->orderBy('id')->column());
    }

    public function report(): array
    {
        return $this->cache->get(fn () => [
            'paid' => (float) $this->query()->andWhere(['state' => 'paid'])->sum('total'),
            'in_stock' => array_map(intval(...), (new Query($this->db))->select(['stock', 'name'])->from('products')->indexBy('name')->orderBy('id')->column()),
        ]);
    }
}
