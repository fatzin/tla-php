<?php
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
return static function (ContainerConfigurator $c): void {
    $c->extension('framework', ['secret' => 'test', 'http_method_override' => false, 'session' => ['handler_id' => null, 'cookie_samesite' => 'lax'], 'csrf_protection' => true,
        'lock' => 'flock', 'mailer' => ['dsn' => 'null://null', 'envelope' => ['sender' => 'shop@example.test']], 'http_client' => ['scoped_clients' => ['rates.client' => ['base_uri' => 'http://127.0.0.1:8099', 'timeout' => 3]]],
        'cache' => ['pools' => ['shop.cache' => ['adapter' => 'cache.adapter.filesystem', 'default_lifetime' => 60], 'wrapped.cache' => ['adapter' => 'cache.adapter.filesystem', 'tags' => true]]],
        'rate_limiter' => ['coupon' => ['policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 hour']],
        'messenger' => ['failure_transport' => 'failed', 'transports' => ['async' => ['dsn' => 'doctrine://default', 'retry_strategy' => ['max_retries' => 1, 'delay' => 0]], 'failed' => 'doctrine://default?queue_name=failed'],
            'routing' => [\App\Message\OrderPlaced::class => 'async', \Symfony\Component\Mailer\Messenger\SendEmailMessage::class => 'sync', \App\Message\Fails::class => 'async'], ],
    ]);
    $c->extension('framework', ['messenger' => ['transports' => ['sync' => 'sync://']]]);
    $c->extension('security', [
        'password_hashers' => [\App\Entity\User::class => ['algorithm' => 'plaintext']],
        'providers' => ['users' => ['entity' => ['class' => \App\Entity\User::class, 'property' => 'email']]],
        'firewalls' => ['api' => ['pattern' => '^/(slots|bookings|ping)', 'stateless' => true, 'provider' => 'users', 'access_token' => ['token_handler' => \App\Service\TokenHandler::class]],
            'main' => ['provider' => 'users', 'lazy' => true, 'form_login' => ['login_path' => '/login', 'check_path' => '/login', 'enable_csrf' => true, 'default_target_path' => '/me'], 'logout' => ['path' => '/logout']]],
        'access_control' => [['path' => '^/slots', 'roles' => 'ROLE_USER'], ['path' => '^/me', 'roles' => 'ROLE_USER']],
    ]);
    $c->extension('doctrine', ['dbal' => ['url' => getenv('SHOP_DATABASE') ?: 'mysql://app:app@db/app?serverVersion=8.4.0'], 'orm' => ['mappings' => ['App' => ['type' => 'attribute', 'dir' => '%kernel.project_dir%/src/Entity', 'prefix' => 'App\\Entity']]]]);
    $c->extension('api_platform', ['title' => 'Bookings', 'formats' => ['jsonld' => ['application/ld+json'], 'json' => ['application/json']]]);
};
