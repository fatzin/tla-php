<?php

use TlaPhp\Php\Attribute\{Invariant, Process, Scenario};
use TlaPhp\Php\Model;

final class Shop
{
    public function __construct(private PDO $db) {}

    public function buy(int $id): bool
    {
        // One statement looks and takes, so nobody can come in between.
        $update = $this->db->prepare('UPDATE products SET stock = stock - 1 WHERE id = ? AND stock > 0');
        $update->execute([$id]);

        return $update->rowCount() === 1;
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
