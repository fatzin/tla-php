<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('products', 'Products::index');
$routes->get('products/(:num)', 'Products::show/$1');
$routes->post('products', 'Products::create');
$routes->post('products/(:num)/take', 'Products::take/$1');
$routes->post('products/(:num)/take-safely', 'Products::takeSafely/$1');

$routes->post('register', 'Users::register');
$routes->post('register-safely', 'Users::registerSafely');
$routes->group('', ['filter' => 'csrf'], static function (RouteCollection $routes): void {
    $routes->get('login', 'Users::loginForm');
    $routes->post('login', 'Users::login');
    $routes->post('logout', 'Users::logout');
});
$routes->get('account', 'Users::account', ['filter' => ['auth', 'csrf', 'secureheaders']]);

$routes->resource('orders', ['controller' => 'Orders', 'only' => ['index', 'show', 'create', 'update', 'delete'], 'placeholder' => '(:num)']);
$routes->patch('orders/(:num)/state', 'Orders::updateSafely/$1');
$routes->post('orders/(:num)/cancel', 'Orders::cancelSafely/$1');
$routes->get('report', 'Orders::report');
$routes->get('broken', static fn () => throw new RuntimeException('This page is broken'));
