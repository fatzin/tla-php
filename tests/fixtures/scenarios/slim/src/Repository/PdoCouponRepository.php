<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class PdoCouponRepository implements CouponRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function findUsesLeft(string $code): ?int
    {
        $statement = $this->pdo->prepare('SELECT uses_left FROM coupons WHERE code = :code');
        $statement->execute(['code' => $code]);
        $row = $statement->fetch();

        return $row === false ? null : (int) $row['uses_left'];
    }

    public function setUsesLeft(string $code, int $uses): void
    {
        $this->pdo->prepare('UPDATE coupons SET uses_left = :uses WHERE code = :code')->execute(['uses' => $uses, 'code' => $code]);
    }

    public function takeOne(string $code): bool
    {
        $statement = $this->pdo->prepare('UPDATE coupons SET uses_left = uses_left - 1 WHERE code = :code AND uses_left > 0');
        $statement->execute(['code' => $code]);

        return $statement->rowCount() === 1;
    }

    public function redeem(string $code, int $customerId): void
    {
        $this->pdo->prepare('INSERT INTO redemptions (code, customer_id) VALUES (?, ?)')->execute([$code, $customerId]);
    }
}
