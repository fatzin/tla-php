<?php

declare(strict_types=1);

namespace App\Repository;

interface CouponRepository
{
    public function findUsesLeft(string $code): ?int;

    public function setUsesLeft(string $code, int $uses): void;

    /** Whether there was a use left to take. */
    public function takeOne(string $code): bool;

    public function redeem(string $code, int $customerId): void;
}
