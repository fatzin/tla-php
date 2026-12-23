<?php
use App\Http\Controllers\{AuthController, CartController, PageController};
use Illuminate\Support\Facades\Route;

Route::get('/', [PageController::class, 'home'])->name('home');
Route::get('/login', [AuthController::class, 'show'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth');
Route::middleware('auth')->group(function () {
    Route::get('/me', [PageController::class, 'me']);
    Route::get('/cart', [CartController::class, 'show']);
    Route::post('/cart/{product:slug}', [CartController::class, 'add'])->whereAlphaNumeric('product');
    Route::post('/checkout', [CartController::class, 'checkout'])->name('checkout');
});
Route::get('/visits', [PageController::class, 'visits']);
Route::view('/about', 'about', ['name' => 'Ana & Bob']);
Route::redirect('/old', '/about', 301);
Route::get('/signed/{id}', fn (int $id) => "signed {$id}")->name('signed')->middleware('signed');
