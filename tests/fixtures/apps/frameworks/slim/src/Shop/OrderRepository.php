<?php

declare(strict_types=1);

namespace App\Shop;

use Closure;
use PDO;
use Throwable;

/** The orders. One that is cancelled stays, with the time. */
final class OrderRepository
{
    private int $depth = 0;

    public function __construct(private readonly PDO $db)
    {
    }

    /** A transaction, or a savepoint inside of another one. */
    public function atomic(Closure $do): mixed
    {
        $name = "level{$this->depth}";
        $this->depth === 0 ? $this->db->beginTransaction() : $this->db->exec("SAVEPOINT {$name}");
        $this->depth++;
        try {
            $result = $do();
            $this->depth === 1 ? $this->db->commit() : $this->db->exec("RELEASE SAVEPOINT {$name}");
            return $result;
        } catch (Throwable $error) {
            $this->depth === 1 ? $this->db->rollBack() : $this->db->exec("ROLLBACK TO SAVEPOINT {$name}");
            throw $error;
        } finally {
            $this->depth--;
        }
    }

    /** @return array{orders: list<array<string, mixed>>, total: int, pages: int} */
    public function page(int $page, ?string $state, int $size = 2): array
    {
        $where = 'orders.deleted_at IS NULL' . ($state === null ? '' : ' AND orders.state = :state');
        $count = $this->db->prepare("SELECT COUNT(*) FROM orders WHERE {$where}");
        $count->execute($state === null ? [] : ['state' => $state]);
        $total = $count->fetchColumn();
        $rows = $this->db->prepare("SELECT orders.id, orders.state, orders.total, orders.version, users.name AS customer FROM orders JOIN users ON users.id = orders.user_id WHERE {$where} ORDER BY orders.id DESC LIMIT :size OFFSET :skip");
        if ($state !== null) {
            $rows->bindValue('state', $state);
        }
        $rows->bindValue('size', $size, PDO::PARAM_INT);
        $rows->bindValue('skip', ($page - 1) * $size, PDO::PARAM_INT);
        $rows->execute();
        return ['orders' => $this->withLines($rows->fetchAll()), 'total' => $total, 'pages' => (int) ceil($total / $size)];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $isLocked = false): ?array
    {
        $statement = $this->db->prepare('SELECT id, state, total, version FROM orders WHERE id = ? AND deleted_at IS NULL' . ($isLocked ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        $order = $statement->fetch();
        return $order === false ? null : $this->withLines([$order])[0];
    }

    /** What is in all of them, in one query. */
    private function withLines(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $lines = $this->db->prepare('SELECT order_id, product_id, name, amount FROM order_lines JOIN products ON products.id = product_id WHERE order_id IN (' . implode(',', array_fill(0, count($orders), '?')) . ') ORDER BY order_lines.id');
        $lines->execute(array_column($orders, 'id'));
        $byOrder = $lines->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
        return array_map(static fn (array $order) => $order + ['lines' => $byOrder[$order['id']] ?? []], $orders);
    }

    public function add(int $user, array $lines): int
    {
        return $this->atomic(function () use ($user, $lines): int {
            $this->db->prepare('INSERT INTO orders (user_id, created_at) VALUES (?, NOW())')->execute([$user]);
            $id = (int) $this->db->lastInsertId();
            foreach ($lines as $line) {
                $this->atomic(fn () => $this->addLine($id, $line['product_id'], $line['amount']));
            }
            $this->db->prepare('UPDATE orders SET total = (SELECT SUM(amount * price) FROM order_lines WHERE order_id = orders.id) WHERE id = ?')->execute([$id]);
            return $id;
        });
    }

    private function addLine(int $order, int $product, int $amount): void
    {
        $take = $this->db->prepare('UPDATE products SET stock = stock - :amount WHERE id = :id AND stock >= :amount2');
        $take->execute(['amount' => $amount, 'id' => $product, 'amount2' => $amount]);
        if ($take->rowCount() === 0) {
            throw new SoldOut($product);
        }
        $this->db->prepare('INSERT INTO order_lines (order_id, product_id, amount, price) SELECT ?, id, ?, price FROM products WHERE id = ?')->execute([$order, $amount, $product]);
    }

    /** Whether it still had this version. */
    public function change(int $id, string $state, int $version): bool
    {
        $change = $this->db->prepare('UPDATE orders SET state = ?, version = version + 1, updated_at = NOW() WHERE id = ? AND version = ?');
        $change->execute([$state, $id, $version]);
        return $change->rowCount() === 1;
    }

    public function save(int $id, string $state, int $version): void
    {
        $this->db->prepare('UPDATE orders SET state = ?, version = ?, updated_at = NOW() WHERE id = ?')->execute([$state, $version, $id]);
    }

    public function cancel(array $order): void
    {
        $this->atomic(function () use ($order): void {
            $this->db->prepare('UPDATE orders SET deleted_at = NOW() WHERE id = ?')->execute([$order['id']]);
            $back = $this->db->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
            foreach ($order['lines'] as $line) {
                $back->execute([$line['amount'], $line['product_id']]);
            }
        });
    }

    /** @return iterable<array<string, mixed>> */
    public function findOpen(string $before): iterable
    {
        $statement = $this->db->prepare("SELECT id FROM orders WHERE state = 'open' AND deleted_at IS NULL AND created_at < ? ORDER BY id");
        $statement->execute([$before]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
            yield $id => $this->find($id);
        }
    }

    /** @return array{paid: float, in_stock: int} */
    public function count(): array
    {
        return [
            'paid' => (float) $this->db->query("SELECT SUM(total) FROM orders WHERE state = 'paid' AND deleted_at IS NULL")->fetchColumn(),
            'in_stock' => (int) $this->db->query('SELECT SUM(stock) FROM products')->fetchColumn(),
        ];
    }
}
