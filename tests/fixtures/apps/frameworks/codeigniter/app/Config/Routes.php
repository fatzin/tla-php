<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('products', 'Products::index');
$routes->get('products/(:num)', 'Products::show/$1');
$routes->post('products', 'Products::create');
$routes->post('products/(:num)/take', 'Products::take/$1');
$routes->post('products/(:num)/take-safely', 'Products::takeSafely/$1');
