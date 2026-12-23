<?php

// What the tables have before each case. The password of both users is "secret".
$secret = '$2y$04$5EogsKTXsSR7ghxPDLM8m.tsJiOKcGvQ8Ms9XcPj1HRpmbPNUYo4C';
return [
    ['products', ['name' => 'tea', 'price' => '2.50', 'stock' => 3]],
    ['products', ['name' => 'last cup', 'price' => '1010.00', 'stock' => 1]],
    ['users', ['email' => 'ana@example.test', 'name' => 'Ana', 'password' => $secret]],
    ['users', ['email' => 'ben@example.test', 'name' => 'Ben', 'password' => $secret]],
    ['orders', ['user_id' => 1, 'state' => 'open', 'total' => '5.00', 'created_at' => '2026-01-02 10:00:00']],
    ['orders', ['user_id' => 2, 'state' => 'paid', 'total' => '1010.00', 'created_at' => '2026-01-03 10:00:00']],
    ['orders', ['user_id' => 1, 'state' => 'open', 'total' => '2.50', 'created_at' => '2026-01-04 10:00:00']],
    ['order_lines', ['order_id' => 1, 'product_id' => 1, 'amount' => 2, 'price' => '2.50']],
    ['order_lines', ['order_id' => 2, 'product_id' => 2, 'amount' => 1, 'price' => '1010.00']],
    ['order_lines', ['order_id' => 3, 'product_id' => 1, 'amount' => 1, 'price' => '2.50']],
];
