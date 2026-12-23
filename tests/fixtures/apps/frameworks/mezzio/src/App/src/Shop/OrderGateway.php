<?php

declare(strict_types=1);

namespace App\Shop;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;

/** The orders. One that is cancelled stays, with the time. */
final class OrderGateway
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function find(int $id, bool $isLocked = false): ?array
    {
        $query = $this->select()->select('o.id', 'o.state', 'o.total', 'o.version')->andWhere('o.id = :id')->setParameter('id', $id, ParameterType::INTEGER);
        $order = ($isLocked ? $query->forUpdate() : $query)->fetchAssociative();
        return $order === false ? null : $this->withLines([$order])[0];
    }

    /** @return array{orders: list<array<string, mixed>>, total: int, pages: int} */
    public function page(int $page, ?string $state, int $size = 2): array
    {
        $query = $this->select();
        if ($state !== null) {
            $query->andWhere($query->expr()->eq('o.state', $query->createNamedParameter($state)));
        }
        $total = (int) (clone $query)->select('COUNT(*)')->fetchOne();
        $orders = $query->select('o.id', 'o.state', 'o.total', 'o.version', 'u.name AS customer')->innerJoin('o', 'users', 'u', 'u.id = o.user_id')
            ->orderBy('o.id', 'DESC')->setMaxResults($size)->setFirstResult(($page - 1) * $size)->fetchAllAssociative();
        return ['orders' => $this->withLines($orders), 'total' => $total, 'pages' => (int) ceil($total / $size)];
    }

    private function select(): QueryBuilder
    {
        return $this->db->createQueryBuilder()->from('orders', 'o')->where('o.deleted_at IS NULL');
    }

    /** What is in all of them, in one query. */
    private function withLines(array $orders): array
    {
        $lines = [];
        $all = $this->db->executeQuery('SELECT l.order_id, l.product_id, p.name, l.amount FROM order_lines l INNER JOIN products p ON p.id = l.product_id WHERE l.order_id IN (?) ORDER BY l.id', [array_column($orders, 'id')], [ArrayParameterType::INTEGER]);
        foreach ($all->iterateAssociative() as ['order_id' => $id, 'product_id' => $product, 'name' => $name, 'amount' => $amount]) {
            $lines[$id][] = compact('product', 'name', 'amount');
        }
        return array_map(static fn (array $order) => $order + ['lines' => $lines[$order['id']] ?? []], $orders);
    }

    /** Each line is a transaction inside of the one of the order. */
    public function add(int $user, array $lines): int
    {
        return $this->db->transactional(function () use ($user, $lines): int {
            $this->db->insert('orders', ['user_id' => $user, 'created_at' => new DateTimeImmutable()], ['created_at' => Types::DATETIME_IMMUTABLE]);
            $id = (int) $this->db->lastInsertId();
            $total = '0.00';
            foreach ($lines as ['product_id' => $product, 'amount' => $amount]) {
                $total += $this->db->transactional(function (Connection $db) use ($id, $product, $amount): float {
                    if ($db->executeStatement('UPDATE products SET stock = stock - :amount WHERE id = :id AND stock >= :amount', ['amount' => $amount, 'id' => $product]) === 0) {
                        throw new SoldOut("Product {$product} is sold out");
                    }
                    $price = $db->fetchOne('SELECT price FROM products WHERE id = ?', [$product]);
                    $db->insert('order_lines', ['order_id' => $id, 'product_id' => $product, 'amount' => $amount, 'price' => $price]);
                    return $price * $amount;
                });
            }
            $this->db->update('orders', ['total' => $total], ['id' => $id]);
            return $id;
        });
    }

    public function save(int $id, string $state, int $version): void
    {
        $this->db->update('orders', ['state' => $state, 'version' => $version, 'updated_at' => new DateTimeImmutable()], ['id' => $id], ['updated_at' => Types::DATETIME_IMMUTABLE]);
    }

    /** Whether it still had this version. */
    public function change(int $id, string $state, int $version): bool
    {
        return $this->db->createQueryBuilder()->update('orders')->set('state', ':state')->set('version', 'version + 1')->where('id = :id', 'version = :version')
            ->setParameters(compact('id', 'state', 'version'))->executeStatement() === 1;
    }

    /** @param (callable(): ?array)|array $order the order, or what finds it inside of the transaction */
    public function cancel(callable|array $order): bool
    {
        $this->db->beginTransaction();
        try {
            $order = is_callable($order) ? $order() : $order;
            if ($order !== null) {
                $this->db->update('orders', ['deleted_at' => date('Y-m-d H:i:s')], ['id' => $order['id']]);
                foreach ($order['lines'] as ['product' => $product, 'amount' => $amount]) {
                    $this->db->executeStatement('UPDATE products SET stock = stock + ? WHERE id = ?', [$amount, $product]);
                }
            }
            $this->db->commit();
            return $order !== null;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    /** @return list<int> */
    public function findOpen(DateTimeImmutable $before): array
    {
        return $this->db->fetchFirstColumn("SELECT id FROM orders WHERE state = 'open' AND deleted_at IS NULL AND created_at < ? ORDER BY id", [$before], [Types::DATETIME_IMMUTABLE]);
    }

    public function count(): array
    {
        return ['paid' => (float) $this->db->fetchOne("SELECT SUM(total) FROM orders WHERE state = 'paid' AND deleted_at IS NULL"), 'in_stock' => $this->db->fetchAllKeyValue('SELECT name, stock FROM products ORDER BY id')];
    }
}
