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
    'register' => <<<'CASE'
        $token = static fn ($page) => preg_match('/name="token" value="([^"]+)"/', $page->body, $match) === 1 ? ['token' => $match[1]] : [];
        say($app->submit('/register.php', ['name' => 'Eve', 'email' => 'eve@example.test', 'password' => 'long enough']));
        $page = $app->get('/register.php');
        say($page);
        say($app->submit('/register.php', $token($page) + ['name' => ' ', 'email' => 'no address', 'password' => 'short']));
        say($app->submit('/register.php', $token($page) + ['name' => 'Eve', 'email' => 'eve@example.test', 'password' => 'long enough']));
        say($app->get('/list.php'));
        say($app->get('/list.php'));
        say($app->submit('/register.php', $token($page) + ['name' => 'Eve <2>', 'email' => 'eve@example.test', 'password' => 'long enough']));
        CASE,
    'list' => <<<'CASE'
        $app->request('POST', '/api.php/products', '{"name":"milk 100%","price":1.2}', ['Content-Type' => 'application/json']);
        say($app->get('/list.php'));
        say($app->get('/list.php?page=2'));
        say($app->get('/list.php?page=x&by=cheap'));
        say($app->get('/list.php?q=' . urlencode('0%')));
        say($app->get('/list.php?q=nothing'));
        CASE,
    // Everything or nothing, and a part of it that may fail alone.
    'transfer' => <<<'CASE'
        $app->submit('/login.php', ['email' => 'ana@example.test', 'password' => 'secret']);
        $give = static fn (string $body) => say($app->request('POST', '/transfer.php', $body, ['Content-Type' => 'application/json']));
        $give('{"to":{"bob@example.test":0.25}}');
        $give('{"to":{"bob@example.test":0.25,"nobody@example.test":0.25}}');
        $give('{"to":{"bob@example.test":5}}');
        $give('{"to":{"bob@example.test":0.5},"tip":3}');
        $give('{"to":');
        CASE,
    'transactions' => <<<'CASE'
        say($app->get('/transactions.php?with=mysqli'));
        say($app->get('/transactions.php?with=pdo'));
        CASE,
    'sessions' => <<<'CASE'
        foreach (['', '', 'long', 'twice', 'renewed', 'aborted', 'given', 'given', '', 'limit-', 'limit-private_no_expire', 'limit-private', 'limit-public'] as $how) {
            say($app->get("/session.php?how={$how}"));
        }
        CASE,
    'stats' => <<<'CASE'
        say($app->get('/stats.php'));
        $app->request('POST', '/api.php/products/1/buy', '{"count":2}', ['Content-Type' => 'application/json']);
        say($app->get('/stats.php'));
        say($app->get('/stats.php?clear=1'));
        CASE,
    'import' => <<<'CASE'
        say($app->command('bin/import.php'));
        say($app->command('bin/import.php', ['--file=nothing.csv']));
        say($app->command('bin/import.php', ['--file=products.csv', '--dry-run']));
        say($app->command('bin/import.php', ['--file=products.csv']));
        CASE,
    // Every way to take rows from PDO.
    'modes' => <<<'CASE'
        say($app->get('/modes.php'));
        CASE,
    'meta' => <<<'CASE'
        say($app->get('/meta.php'));
        CASE,
];
