<?php

// What clients do to this application, by name: $app is one browser, and say() writes down what it was answered.
// scripts/run-on-plain-app.php sends them to the web server of PHP with MySQL, and keeps the answers in answers.json.
// PlainAppTest runs them as scenarios, which have to get the same ones.
return [
    'home' => <<<'CASE'
        say($app->get('/'));
        CASE,
    'index' => <<<'CASE'
        say($app->get('/index.php?x=1'));
        CASE,
    'login_page' => <<<'CASE'
        say($app->get('/login.php'));
        CASE,
    'login' => <<<'CASE'
        say($app->get('/account.php'));
        say($app->submit('/login.php', ['email' => 'ana@example.test', 'password' => 'secret']));
        say($app->get('/account.php'));
        say($app->get('/account.php'));
        say($app->get('/logout.php'));
        say($app->get('/account.php'));
        CASE,
    'login_wrong' => <<<'CASE'
        say($app->submit('/login.php', ['email' => 'ana@example.test', 'password' => 'other']));
        say($app->submit('/login.php', ['email' => "x' OR '1'='1", 'password' => '']));
        CASE,
    'redeem' => <<<'CASE'
        $app->submit('/login.php', ['email' => 'ana@example.test', 'password' => 'secret']);
        say($app->get('/redeem.php'));
        say($app->submit('/redeem.php', ['code' => 'WELCOME']));
        say($app->submit('/redeem.php', ['code' => 'WELCOME']));
        say($app->submit('/redeem.php', ['code' => "O'Hara"]));
        say($app->submit('/redeem.php', ['code' => 'nope']));
        say($app->get('/account.php'));
        CASE,
    'redeem_guest' => <<<'CASE'
        say($app->submit('/redeem.php', ['code' => 'WELCOME']));
        CASE,
    'api_list' => <<<'CASE'
        say($app->get('/api.php/products'));
        say($app->get('/api.php/products?most=5'));
        say($app->get('/api.php'));
        say($app->get('/api.php/other/thing'));
        CASE,
    'api_buy' => <<<'CASE'
        say($app->request('POST', '/api.php/products/1/buy', '{"count":2}', ['Content-Type' => 'application/json']));
        say($app->request('POST', '/api.php/products/1/buy', '{"count":2}', ['Content-Type' => 'application/json']));
        say($app->request('POST', '/api.php/products/9/buy', '{}', ['Content-Type' => 'application/json']));
        CASE,
    'api_new' => <<<'CASE'
        say($app->request('POST', '/api.php/products', '{"name":"milk","price":1.2}', ['Content-Type' => 'application/json']));
        say($app->request('POST', '/api.php/products', '{"name":"milk","price":1.2}', ['Content-Type' => 'application/json']));
        say($app->request('PUT', '/api.php/products', '{}', ['Content-Type' => 'application/json']));
        CASE,
    'handler' => <<<'CASE'
        say($app->get('/broken.php'));
        CASE,
    'fatal' => <<<'CASE'
        say($app->get('/fatal.php'));
        CASE,
    'admin' => <<<'CASE'
        say($app->get('/admin/'));
        say($app->get('/admin/index.php'));
        CASE,
    'report' => <<<'CASE'
        say($app->command('bin/report.php', [2]));
        say($app->command('bin/report.php', [50]));
        say($app->command('bin/report.php'));
        CASE,
];
