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
    'register' => <<<'CASE'
        say($app->submit('/register', ['name' => 'Eve', 'email' => 'eve@example.test', 'password' => 'long enough']));
        say($app->submit('/register', ['name' => 'Eve again', 'email' => 'eve@example.test', 'password' => 'long enough']));
        say($app->submit('/register', ['name' => '', 'email' => 'no address', 'password' => 'short']));
        CASE,
    // Who is not logged in is sent to the login. The form has a token, and a message is shown once.
    'login' => <<<'CASE'
        $token = static fn ($page) => preg_match('/name="([\w-]+)" value="([^"]+)"/', $page->body, $match) === 1 ? [$match[1] => $match[2]] : [];
        say($app->get('/account'));
        $page = $app->get('/login');
        say($page);
        say($app->submit('/login', $token($page) + ['email' => 'ana@example.test', 'password' => 'wrong']));
        $page = $app->get('/login');
        say($page);
        say($app->submit('/login', $token($page) + ['email' => 'ana@example.test', 'password' => 'secret']));
        $page = $app->get('/account');
        say($page);
        say($app->get('/account'));
        say($app->submit('/logout', $token($page)));
        say($app->get('/account'));
        CASE,
    'login_forged' => <<<'CASE'
        $app->get('/login');
        say($app->submit('/login', ['email' => 'ana@example.test', 'password' => 'secret']));
        say($app->get('/account'));
        CASE,
    // All lines or nothing: the second order has one that is sold out, after one that is not.
    'order' => <<<'CASE'
        $order = static fn (string $body) => say($app->request('POST', '/orders', $body, ['Content-Type' => 'application/json', 'Accept' => 'application/json']));
        $order('{"user_id":1,"lines":[{"product_id":1,"amount":2},{"product_id":2,"amount":1}]}');
        $order('{"user_id":1,"lines":[{"product_id":1,"amount":1},{"product_id":2,"amount":1}]}');
        $order('{"user_id":"x","lines":[{"product_id":1,"amount":0}]}');
        $order('{"user_id":1,"lines":');
        say($app->get('/products'));
        CASE,
    'orders' => <<<'CASE'
        say($app->get('/orders'));
        say($app->get('/orders?page=2'));
        say($app->get('/orders?page=9'));
        say($app->get('/orders?state=paid'));
        say($app->get('/orders?state=' . urlencode("' OR 1=1 -- ")));
        CASE,
    // Who saves says which version was changed: an old one is refused.
    'edit' => <<<'CASE'
        $edit = static fn (int $id, string $body) => say($app->request('PUT', "/orders/{$id}", $body, ['Content-Type' => 'application/json', 'Accept' => 'application/json']));
        $edit(1, '{"version":1,"state":"paid"}');
        $edit(1, '{"version":1,"state":"open"}');
        $edit(1, '{"version":2,"state":"sent"}');
        $edit(99, '{"version":1,"state":"paid"}');
        say($app->get('/orders/1'));
        CASE,
    // The row stays, and what was in the order is in stock again.
    'cancel' => <<<'CASE'
        say($app->request('DELETE', '/orders/1'));
        say($app->request('DELETE', '/orders/1'));
        say($app->get('/orders/1'));
        say($app->get('/orders'));
        CASE,
    // From the cache, until an order is cancelled.
    'report' => <<<'CASE'
        say($app->get('/report'));
        $app->submit('/products/1/take', []);
        say($app->get('/report'));
        $app->request('DELETE', '/orders/2');
        say($app->get('/report'));
        CASE,
    'broken' => <<<'CASE'
        say($app->get('/broken'));
        say($app->request('PATCH', '/products'));
        CASE,
];
