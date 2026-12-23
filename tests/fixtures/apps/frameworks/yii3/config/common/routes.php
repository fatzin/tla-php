<?php

declare(strict_types=1);

use App\Shop\Products;
use Yiisoft\Router\Route;

return [
    Route::get('/products')->action([Products::class, 'list'])->name('products'),
    Route::post('/products')->action([Products::class, 'add'])->name('products/add'),
    Route::get('/products/{id:\d+}')->action([Products::class, 'show'])->name('products/show'),
    Route::post('/products/{id:\d+}/take')->action([Products::class, 'take'])->name('products/take'),
    Route::post('/products/{id:\d+}/take-safely')->action([Products::class, 'takeSafely'])->name('products/take-safely'),
];
