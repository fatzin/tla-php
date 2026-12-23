<?php

declare(strict_types=1);

use App\Shop\Middleware\JsonBody;
use App\Shop\Middleware\NeedUser;
use App\Shop\Orders;
use App\Shop\Products;
use App\Shop\Users;
use Yiisoft\Csrf\CsrfTokenMiddleware;
use Yiisoft\Router\Group;
use Yiisoft\Router\Route;
use Yiisoft\Session\SessionMiddleware;

return [
    Route::get('/products')->action([Products::class, 'list'])->name('products'),
    Route::post('/products')->action([Products::class, 'add'])->name('products/add'),
    Route::get('/products/{id:\d+}')->action([Products::class, 'show'])->name('products/show'),
    Route::post('/products/{id:\d+}/take')->action([Products::class, 'take'])->name('products/take'),
    Route::post('/products/{id:\d+}/take-safely')->action([Products::class, 'takeSafely'])->name('products/take-safely'),
    Route::post('/register')->action([Users::class, 'register'])->name('register'),
    Route::post('/register-safely')->action([Users::class, 'registerSafely'])->name('register-safely'),
    Group::create()->middleware(SessionMiddleware::class, CsrfTokenMiddleware::class)->routes(
        Route::get('/login')->action([Users::class, 'showLogin'])->name('login'),
        Route::post('/login')->action([Users::class, 'logIn'])->name('login/send'),
        Group::create('/')->middleware(NeedUser::class)->routes(
            Route::get('account')->action([Users::class, 'account'])->name('account'),
            Route::post('logout')->action([Users::class, 'logOut'])->name('logout'),
        ),
    ),
    Group::create('/orders')->middleware(JsonBody::class)->namePrefix('orders/')->routes(
        Route::get('')->action([Orders::class, 'list'])->name('list'),
        Route::post('')->action([Orders::class, 'add'])->name('add'),
        Route::get('/{id:\d+}')->action([Orders::class, 'show'])->name('show'),
        Route::put('/{id:\d+}')->action([Orders::class, 'edit'])->name('edit'),
        Route::patch('/{id:\d+}/state')->action([Orders::class, 'editSafely'])->name('edit-safely'),
        Route::delete('/{id:\d+}')->action([Orders::class, 'cancel'])->name('cancel'),
        Route::post('/{id:\d+}/cancel')->action([Orders::class, 'cancelSafely'])->name('cancel-safely'),
    ),
    Route::get('/report')->action([Orders::class, 'report'])->name('report'),
    Route::get('/broken')->action(static fn () => throw new RuntimeException('This page is broken'))->name('broken'),
];
