<?php

// What clients do to this application, by name: $app is one browser, and say() writes down what it was answered.
// scripts/run-on-laravel-app.php runs these texts with PHP and MySQL, and keeps the answers in answers.json. LaravelAppTest
// runs them as scenarios, which have to get the same ones.
return [
    // Pages, with the session, the cookies and Blade.
    'home' => <<<'CASE'
        say($app->request('GET', '/', null, ['Accept' => 'text/html']));
        CASE,
    'about' => <<<'CASE'
        say($app->request('GET', '/about', null, ['Accept' => 'text/html']));
        CASE,
    'old' => <<<'CASE'
        say($app->get('/old'));
        CASE,
    'up' => <<<'CASE'
        say($app->request('GET', '/up', null, ['Accept' => 'application/json']));
        CASE,
    'none' => <<<'CASE'
        say($app->request('GET', '/nope', null, ['Accept' => 'text/html']));
        say($app->get('/nope'));
        CASE,
    'method' => <<<'CASE'
        say($app->request('DELETE', '/about'));
        say($app->request('OPTIONS', '/about'));
        say($app->request('HEAD', '/about'));
        CASE,
    'visits' => <<<'CASE'
        say($app->get('/visits'));
        say($app->get('/visits'));
        CASE,
    'me_guest' => <<<'CASE'
        say($app->request('GET', '/me', null, ['Accept' => 'text/html']));
        say($app->get('/me'));
        CASE,
    'login' => <<<'CASE'
        $app->request('GET', '/me', null, ['Accept' => 'text/html']);
        $page = say($app->request('GET', '/login', null, ['Accept' => 'text/html']));
        say($app->submit('/login', ['_token' => token($page), 'email' => 'ana@example.test', 'password' => 'secret', 'remember' => 1]));
        say($app->get('/me'));
        say($app->submit('/logout', ['_token' => token($app->request('GET', '/login', null, ['Accept' => 'text/html']))]));
        say($app->get('/me'));
        CASE,
    'login_wrong' => <<<'CASE'
        $page = $app->request('GET', '/login', null, ['Accept' => 'text/html']);
        say($app->request('POST', '/login', http_build_query(['_token' => token($page), 'email' => 'ana@example.test', 'password' => 'wrong']), ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'text/html', 'Referer' => 'http://localhost/login']));
        say($app->request('GET', '/login', null, ['Accept' => 'text/html']));
        CASE,
    'login_invalid' => <<<'CASE'
        $page = $app->request('GET', '/login', null, ['Accept' => 'text/html']);
        say($app->submit('/login', ['_token' => token($page), 'email' => 'ana']));
        CASE,
    'login_throttle' => <<<'CASE'
        $page = $app->request('GET', '/login', null, ['Accept' => 'text/html']);
        for ($i = 0; $i < 5; $i++) {
            $app->submit('/login', ['_token' => token($page), 'email' => 'ana@example.test', 'password' => 'wrong']);
        }
        say($app->submit('/login', ['_token' => token($page), 'email' => 'ana@example.test', 'password' => 'secret']));
        CASE,
    'csrf' => <<<'CASE'
        say($app->submit('/login', ['_token' => 'no', 'email' => 'ana@example.test', 'password' => 'secret']));
        CASE,
    'cart' => <<<'CASE'
        $app = $app->as('ana@example.test');
        say($app->post('/cart/tea'));
        $app->post('/cart/tea');
        $app->post('/cart/cup');
        say($app->request('GET', '/cart', null, ['Accept' => 'text/html']));
        say($app->post('/checkout'));
        say($app->request('GET', '/', null, ['Accept' => 'text/html']));
        CASE,
    'cart_missing' => <<<'CASE'
        $app = $app->as('ana@example.test');
        say($app->post('/cart/nothing'));
        say($app->post('/cart/a-b'));
        CASE,
    'checkout_sold_out' => <<<'CASE'
        $app = $app->as('ana@example.test');
        $app->post('/cart/tea');
        $app->post('/cart/gone');
        say($app->post('/checkout'));
        CASE,
    'signed' => <<<'CASE'
        say($app->get('/signed/3'));
        CASE,

    // The API: tokens, policies, resources, validation.
    'products' => <<<'CASE'
        say($app->get('/api/products'));
        say($app->get('/api/products?page=2&q=e'));
        CASE,
    'product' => <<<'CASE'
        say($app->get('/api/products/1'));
        say($app->get('/api/products/9'));
        say($app->request('GET', '/api/products/9', null, ['Accept' => 'text/html']));
        CASE,
    'token' => <<<'CASE'
        $answer = say($app->post('/api/tokens', ['email' => 'ana@example.test', 'password' => 'secret']));
        $token = json_decode($answer->body, true)['token'];
        say($app->request('GET', '/api/user', null, ['Authorization' => "Bearer {$token}"]));
        say($app->post('/api/tokens', ['email' => 'ana@example.test', 'password' => 'no']));
        CASE,
    'user_guest' => <<<'CASE'
        say($app->get('/api/user'));
        say($app->request('GET', '/api/user', null, ['Accept' => 'text/html']));
        CASE,
    'take' => <<<'CASE'
        say($app->request('POST', '/api/products/2/take', null, ['Authorization' => 'Bearer ana']));
        say($app->request('POST', '/api/products/2/take', null, ['Authorization' => 'Bearer ana']));
        say($app->request('POST', '/api/products/2/take', null, ['Authorization' => 'Bearer nobody']));
        CASE,
    'update' => <<<'CASE'
        say($app->request('PUT', '/api/products/1', ['price' => 3.5, 'name' => 'GREEN tea'], ['Authorization' => 'Bearer shop']));
        say($app->request('PUT', '/api/products/1', ['price' => 3.5], ['Authorization' => 'Bearer ana']));
        say($app->request('PUT', '/api/products/1', ['price' => 'x', 'stock' => 101, 'name' => str_repeat('n', 21)], ['Authorization' => 'Bearer shop']));
        CASE,
    'order' => <<<'CASE'
        say($app->request('POST', '/api/orders', ['items' => ['tea' => 2, 'cup' => 1]], ['Authorization' => 'Bearer ana']));
        say($app->request('GET', '/api/orders', null, ['Authorization' => 'Bearer ana']));
        CASE,
    'order_sold_out' => <<<'CASE'
        say($app->request('POST', '/api/orders', ['items' => ['tea' => 2, 'gone' => 1]], ['Authorization' => 'Bearer ana']));
        CASE,
    'order_unknown' => <<<'CASE'
        say($app->request('POST', '/api/orders', ['items' => ['milk' => 2]], ['Authorization' => 'Bearer ana']));
        CASE,
    'order_invalid' => <<<'CASE'
        say($app->request('POST', '/api/orders', [], ['Authorization' => 'Bearer ana']));
        say($app->request('POST', '/api/orders', ['items' => ['tea' => 0, 'cup' => 'x']], ['Authorization' => 'Bearer ana']));
        say($app->request('POST', '/api/orders', '{"items":', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json']));
        CASE,
    'order_blocked' => <<<'CASE'
        say($app->request('POST', '/api/orders', ['items' => ['tea' => 1]], ['Authorization' => 'Bearer bob']));
        CASE,
    'order_show' => <<<'CASE'
        say($app->request('GET', '/api/orders/1', null, ['Authorization' => 'Bearer ana']));
        say($app->request('GET', '/api/orders/2', null, ['Authorization' => 'Bearer ana']));
        say($app->request('DELETE', '/api/orders/1', null, ['Authorization' => 'Bearer ana']));
        say($app->request('GET', '/api/orders/1', null, ['Authorization' => 'Bearer ana']));
        CASE,
    'pay' => <<<'CASE'
        say($app->request('POST', '/api/orders/1/pay', null, ['Authorization' => 'Bearer ana']));
        say($app->request('POST', '/api/orders/1/pay', null, ['Authorization' => 'Bearer ana']));
        CASE,
    'api_as' => <<<'CASE'
        $app = $app->as('ana@example.test');
        say($app->get('/api/user'));
        CASE,

    // The cache, locks, limits, files and other servers.
    'total' => <<<'CASE'
        say($app->get('/api/total'));
        say($app->get('/api/total'));
        CASE,
    'locked' => <<<'CASE'
        say($app->post('/api/locked/1'));
        CASE,
    'coupon' => <<<'CASE'
        say($app->post('/api/coupon'));
        say($app->post('/api/coupon'));
        say($app->post('/api/coupon'));
        CASE,
    'rate' => <<<'CASE'
        say($app->get('/api/rate'));
        say($app->get('/api/rate?of=down'));
        say($app->get('/api/rate?of=nothing'));
        CASE,
    'upload' => <<<'CASE'
        say($app->request('POST', '/api/upload?n=1', 'hello', ['Content-Type' => 'text/plain']));
        say($app->request('POST', '/api/upload?n=2', 'hello you', ['Content-Type' => 'text/plain']));
        CASE,
    'tags' => <<<'CASE'
        say($app->get('/api/tags'));
        CASE,
    'fails' => <<<'CASE'
        say($app->get('/api/fails'));
        say($app->request('GET', '/api/fails', null, ['Accept' => 'text/html']));
        CASE,

    // Commands.
    'report' => <<<'CASE'
        say($app->command('shop:report'));
        say($app->command('shop:report', ['--table' => true]));
        CASE,
    'report_empty' => <<<'CASE'
        say($app->command('shop:report', ['--since' => '2090-01-01']));
        CASE,
    'restock' => <<<'CASE'
        say($app->command('shop:restock', ['sku' => 'cup', '--by' => 4]));
        CASE,
    'tables_users' => <<<'CASE'
        say($app->command('shop:tables', ['table' => 'users']));
        CASE,
    'tables_products' => <<<'CASE'
        say($app->command('shop:tables', ['table' => 'products']));
        CASE,
    'tables_orders' => <<<'CASE'
        say($app->command('shop:tables', ['table' => 'orders']));
        CASE,
    'tables_lines' => <<<'CASE'
        say($app->command('shop:tables', ['table' => 'lines']));
        CASE,
    'tables_jobs' => <<<'CASE'
        say($app->command('shop:tables', ['table' => 'jobs']));
        CASE,
    'tables' => <<<'CASE'
        say($app->command('shop:list'));
        CASE,
];
