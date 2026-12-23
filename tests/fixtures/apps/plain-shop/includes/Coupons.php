<?php

final class Coupons
{
    public function __construct(private mysqli $db)
    {
    }

    public function find(string $code): ?object
    {
        $result = $this->db->query("SELECT * FROM coupons WHERE code = '" . $this->db->real_escape_string($code) . "'");
        return $result->fetch_object();
    }

    /** @return float what the user gets */
    public function redeem(int $user, string $code): float
    {
        $coupon = $this->find($code);
        if ($coupon === null) {
            throw new DomainException('There is no such coupon');
        }
        if ($coupon->used >= $coupon->uses) {
            throw new DomainException('This coupon is used up');
        }
        $this->db->query("UPDATE coupons SET used = used + 1 WHERE id = {$coupon->id}");
        $statement = $this->db->prepare('INSERT INTO redemptions (coupon_id, user_id) VALUES (?, ?)');
        $statement->bind_param('ii', $coupon->id, $user);
        $statement->execute();
        $statement = $this->db->prepare('UPDATE users SET credit = credit + ? WHERE id = ?');
        $statement->bind_param('di', $coupon->amount, $user);
        $statement->execute();
        return (float) $coupon->amount;
    }
}
