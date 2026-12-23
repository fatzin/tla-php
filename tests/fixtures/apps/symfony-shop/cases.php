<?php

// What clients do to this application, by name: $app is one browser, and say() writes down what it was answered.
// scripts/run-on-symfony.php runs these texts with PHP and MySQL, and keeps the answers in answers.json. SymfonyAppTest
// runs them as scenarios, which have to get the same ones.
return [
    'ping' => <<<'CASE'
        say($app->request('GET', '/ping', null, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'ping_post' => <<<'CASE'
        say($app->request('POST', '/ping', null, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'none' => <<<'CASE'
        say($app->request('GET', '/nope', null, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take_anon' => <<<'CASE'
        say($app->request('POST', '/slots/1/take', null, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take' => <<<'CASE'
        say($app->request('POST', '/slots/1/take', null, ['Authorization' => 'Bearer ana', 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take_full' => <<<'CASE'
        say($app->request('POST', '/slots/2/take', null, ['Authorization' => 'Bearer ana', 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take_404' => <<<'CASE'
        say($app->request('POST', '/slots/9/take', null, ['Authorization' => 'Bearer ana', 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take_word' => <<<'CASE'
        say($app->request('POST', '/slots/abc/take', null, ['Authorization' => 'Bearer ana', 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take_badtoken' => <<<'CASE'
        say($app->request('POST', '/slots/1/take', null, ['Authorization' => 'Bearer nobody', 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'take_html' => <<<'CASE'
        say($app->request('POST', '/slots/1/take', null, ['Authorization' => 'Bearer ana', 'Accept' => 'text/html']));
        CASE,
    'book' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":1}', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'book_ld' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":1}', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/ld+json', 'Accept' => 'application/ld+json']));
        CASE,
    'book_full' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":2}', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'book_anon' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":1}', ['Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'book_negative' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":-1}', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'book_type' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":"x"}', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'book_syntax' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'book_media' => <<<'CASE'
        say($app->request('POST', '/bookings', '<x/>', ['Authorization' => 'Bearer ana', 'Content-Type' => 'text/xml', 'Accept' => 'application/json']));
        CASE,
    'book_missing' => <<<'CASE'
        say($app->request('POST', '/bookings', '{"slotId":7}', ['Authorization' => 'Bearer ana', 'Content-Type' => 'application/json', 'Accept' => 'application/json']));
        CASE,
    'list' => <<<'CASE'
        say($app->request('GET', '/bookings', null, ['Accept' => 'application/json']));
        CASE,
    'list_ld' => <<<'CASE'
        say($app->request('GET', '/bookings', null, ['Accept' => 'application/ld+json']));
        CASE,
    'one' => <<<'CASE'
        say($app->request('GET', '/bookings/1', null, ['Accept' => 'application/json']));
        CASE,
    'one_404' => <<<'CASE'
        say($app->request('GET', '/bookings/5', null, ['Accept' => 'application/ld+json']));
        CASE,
    'entry' => <<<'CASE'
        say($app->request('GET', '/index.jsonld', null, ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']));
        CASE,
    'put' => <<<'CASE'
        say($app->request('PUT', '/bookings/1', '{}', ['Accept' => 'application/json']));
        CASE,
    'ping_json' => <<<'CASE'
        say($app->request('GET', '/ping?a=1', null, ['Accept' => 'application/json', 'X-Any' => '1']));
        CASE,
    'options' => <<<'CASE'
        say($app->request('OPTIONS', '/bookings', null, ['Accept' => 'application/json']));
        CASE,
    'head' => <<<'CASE'
        say($app->request('HEAD', '/bookings', null, ['Accept' => 'application/json']));
        CASE,
    'count' => <<<'CASE'
        say($app->get("/count"));
        say($app->get("/count"));
        say((new App())->get("/count"));
        CASE,
    'me_anon' => <<<'CASE'
        say($app->get("/me"));
        CASE,
    'login' => <<<'CASE'
        $p = say($app->get("/login"));
        say($app->submit("/login", ["_username" => "ana", "_password" => "pw", "_csrf_token" => token($p)]));
        say($app->get("/me"));
        say($app->get("/me"));
        say($app->get("/logout"));
        say($app->get("/me"));
        CASE,
    'login_bad' => <<<'CASE'
        $p = $app->get("/login");
        say($app->submit("/login", ["_username" => "ana", "_password" => "no", "_csrf_token" => token($p)]));
        say($app->get("/login"));
        say($app->get("/login"));
        CASE,
    'login_nocsrf' => <<<'CASE'
        say($app->submit("/login", ["_username" => "ana", "_password" => "pw"]));
        say($app->get("/login"));
        CASE,
    'login_target' => <<<'CASE'
        say($app->get("/me"));
        $p = $app->get("/login");
        say($app->submit("/login", ["_username" => "ana", "_password" => "pw", "_csrf_token" => token($p)]));
        CASE,
    'flash' => <<<'CASE'
        say($app->get("/flash?add=1"));
        say($app->get("/flash"));
        say($app->get("/flash"));
        CASE,
    'order' => <<<'CASE'
        say($app->post("/orders", ["email" => "bob@example.test", "amount" => 3]));
        CASE,
    'order_bad' => <<<'CASE'
        say($app->post("/orders", "{nope"));
        CASE,
    'order_fails' => <<<'CASE'
        say($app->post("/orders", ["email" => "bob@example.test", "amount" => 3, "fails" => true]));
        CASE,
    'rate' => <<<'CASE'
        say($app->post("/orders/1/rate"));
        CASE,
    'rate_500' => <<<'CASE'
        say($app->post("/orders/1/rate?of=down"));
        CASE,
    'rate_404' => <<<'CASE'
        say($app->post("/orders/1/rate?of=nothing"));
        CASE,
    'rate_text' => <<<'CASE'
        say($app->post("/orders/1/rate?of=text"));
        CASE,
    'rate_none' => <<<'CASE'
        say($app->post("/orders/9/rate"));
        CASE,
    'locked' => <<<'CASE'
        say($app->post("/locked/1"));
        say($app->post("/locked/1"));
        CASE,
    'locked_none' => <<<'CASE'
        say($app->post("/locked/9"));
        say($app->post("/locked/9"));
        CASE,
    'total' => <<<'CASE'
        say($app->get("/total"));
        say($app->post("/locked/1"));
        say($app->get("/total"));
        CASE,
    'coupon' => <<<'CASE'
        say($app->post("/coupon"));
        say($app->post("/coupon"));
        say($app->post("/coupon"));
        CASE,
    'form_get' => <<<'CASE'
        say($app->get("/form"));
        CASE,
    'form_ok' => <<<'CASE'
        $p = $app->get("/form");
        say($app->submit("/form", ["form" => ["email" => "x@example.test", "amount" => "4", "_token" => token($p)]]));
        CASE,
    'form_bad' => <<<'CASE'
        $p = $app->get("/form");
        say($app->submit("/form", ["form" => ["email" => "nope", "amount" => "-1", "_token" => token($p)]]));
        CASE,
    'form_words' => <<<'CASE'
        $p = $app->get("/form");
        say($app->submit("/form", ["form" => ["email" => "", "amount" => "abc", "_token" => token($p), "more" => "1"]]));
        CASE,
    'form_nocsrf' => <<<'CASE'
        say($app->submit("/form", ["form" => ["email" => "x@example.test", "amount" => "4"]]));
        CASE,
    'upload' => <<<'CASE'
        say($app->post("/upload?n=1", "hello"));
        say($app->post("/upload?n=1", "hi"));
        CASE,
    'cmd' => <<<'CASE'
        say($app->command("app:points", ["ana", "7"]));
        say($app->command("app:points", ["email" => "ana", "--double" => true]));
        CASE,
    'cmd_none' => <<<'CASE'
        say($app->command("app:points", ["zed"]));
        CASE,
    'tagged' => <<<'CASE'
        $app->post('/orders', ['email' => 'zed@example.test', 'amount' => 7]);
        say($app->get('/tags/tagged'));
        $app->post('/orders', ['email' => 'zed@example.test', 'amount' => 7]);
        say($app->get('/tags/tagged'));
        say($app->request('DELETE', '/tags/tagged?tag=orders'));
        say($app->get('/tags/tagged'));
        say($app->request('DELETE', '/tags/tagged?tag=none'));
        say($app->get('/tags/tagged'));
        CASE,
    'wrapped' => <<<'CASE'
        $app->post('/orders', ['email' => 'zed@example.test', 'amount' => 7]);
        say($app->get('/tags/wrapped'));
        $app->post('/orders', ['email' => 'zed@example.test', 'amount' => 7]);
        say($app->get('/tags/wrapped'));
        say($app->request('DELETE', '/tags/wrapped?tag=orders'));
        say($app->get('/tags/wrapped'));
        say($app->request('DELETE', '/tags/wrapped?tag=none'));
        say($app->get('/tags/wrapped'));
        CASE,
];
