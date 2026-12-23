<?php

use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

final class Shop
{
    public function __construct(private PDO $db) {}

    public function buy(int $id): bool
    {
        $query = $this->db->prepare('SELECT stock FROM products WHERE id = ?');
        $query->execute([$id]);
        if ($query->fetchColumn() < 1) {
            return false;
        }
        $this->db->prepare('UPDATE products SET stock = stock - 1 WHERE id = ?')->execute([$id]);

        return true;
    }
}

#[Scenario]
final class StockScenario
{
    public function setUp(): void
    {
        Model::table('products', ['stock' => 'int']);
        Model::insert('products', ['stock' => 1]);
    }

    #[Process(times: 2)]
    public function buy(Shop $shop): void
    {
        $shop->buy(1);
    }

    #[Invariant]
    public function stockIsNeverNegative(): bool
    {
        return Model::rows('products')[0]['stock'] >= 0;
    }
}
