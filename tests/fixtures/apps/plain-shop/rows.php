<?php

// What the tables have before each case.
return [
    // The password is "secret".
    ['users', ['name' => 'Ana', 'email' => 'ana@example.test', 'password' => '$2y$04$Zyo1DwSe3mMV1gN.kMEiI.3d0mHbgLNcyoXvEex3FfBMNz052F66.', 'credit' => '1.00']],
    ['users', ['name' => 'Bob', 'email' => 'bob@example.test', 'password' => '$2y$04$Zyo1DwSe3mMV1gN.kMEiI.3d0mHbgLNcyoXvEex3FfBMNz052F66.', 'credit' => '0.00']],
    ['products', ['name' => 'tea', 'price' => '2.50', 'stock' => 3]],
    ['products', ['name' => 'last <cup>', 'price' => '1010.00', 'stock' => 1]],
    ['coupons', ['code' => 'WELCOME', 'amount' => '5.50', 'uses' => 1, 'used' => 0]],
    ['coupons', ['code' => "O'Hara", 'amount' => '1.00', 'uses' => 2, 'used' => 2]],
];
