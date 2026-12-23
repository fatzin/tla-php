<?php

// What is in the database before each case. The passwords are `secret`.
$password = '$2y$04$Zyo1DwSe3mMV1gN.kMEiI.3d0mHbgLNcyoXvEex3FfBMNz052F66.';
return [
    ['users', ['name' => 'Ana', 'email' => 'ana@example.test', 'password' => $password]],
    ['users', ['name' => 'Shop', 'email' => 'shop@example.test', 'password' => $password, 'is_admin' => 1]],
    ['users', ['name' => 'Bob', 'email' => 'bob@example.test', 'password' => $password, 'is_blocked' => 1]],
    ['products', ['name' => 'tea', 'slug' => 'tea', 'price' => '2.50', 'stock' => 3]],
    ['products', ['name' => 'last cup', 'slug' => 'cup', 'price' => '10.00', 'stock' => 1]],
    ['products', ['name' => 'gone', 'slug' => 'gone', 'price' => '1.00', 'stock' => 0]],
    ['orders', ['user_id' => 1, 'total' => '5.00']],
    ['lines', ['order_id' => 1, 'product_id' => 1, 'count' => 2, 'price' => '2.50']],
    ['orders', ['user_id' => 2, 'total' => '1.00', 'status' => 'paid']],
    ['personal_access_tokens', ['tokenable_type' => 'App\Models\User', 'tokenable_id' => 1, 'name' => 'test', 'token' => hash('sha256', 'ana'), 'abilities' => '["*"]']],
    ['personal_access_tokens', ['tokenable_type' => 'App\Models\User', 'tokenable_id' => 2, 'name' => 'test', 'token' => hash('sha256', 'shop'), 'abilities' => '["*"]']],
    ['personal_access_tokens', ['tokenable_type' => 'App\Models\User', 'tokenable_id' => 3, 'name' => 'test', 'token' => hash('sha256', 'bob'), 'abilities' => '["*"]']],
];
