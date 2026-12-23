<?php

// What clients do to the same shop in each framework: see ../plain-shop/cases.php.
return [
    'list' => <<<'CASE'
        say($app->get('/products'));
        CASE,
    'show' => <<<'CASE'
        say($app->get('/products/2'));
        say($app->get('/products/99'));
        say($app->get('/nothing/here'));
        CASE,
    'add' => <<<'CASE'
        say($app->submit('/products', ['name' => 'milk "whole"', 'price' => '1.2', 'stock' => '4']));
        say($app->submit('/products', ['name' => 'milk "whole"', 'price' => '1.2']));
        say($app->submit('/products', ['name' => '']));
        say($app->get('/products'));
        CASE,
    'take' => <<<'CASE'
        say($app->submit('/products/2/take', []));
        say($app->submit('/products/2/take', []));
        say($app->submit('/products/99/take', []));
        CASE,
    'take_safely' => <<<'CASE'
        say($app->submit('/products/2/take-safely', []));
        say($app->submit('/products/2/take-safely', []));
        say($app->submit('/products/1/take-safely', []));
        CASE,
];
