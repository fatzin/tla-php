<?php
use App\Http\Controllers\{OrderController, ProductController, ToolController};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}', [ProductController::class, 'show']);
Route::post('/tokens', [ToolController::class, 'token']);
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', fn (Request $request) => $request->user());
    Route::post('/products/{product}/take', [ProductController::class, 'take']);
    Route::put('/products/{product}', [ProductController::class, 'update'])->can('update', 'product');
    Route::apiResource('orders', OrderController::class)->except('update');
    Route::post('/orders/{order}/pay', [OrderController::class, 'pay']);
});
Route::get('/total', [ToolController::class, 'total']);
Route::post('/locked/{id}', [ToolController::class, 'locked']);
Route::post('/coupon', [ToolController::class, 'coupon']);
Route::get('/rate', [ToolController::class, 'rate']);
Route::post('/upload', [ToolController::class, 'upload']);
Route::get('/tags', [ToolController::class, 'tags']);
Route::get('/fails', fn () => throw new RuntimeException('secret'));
// Looks first and then writes: a second request at the same time gets the error of the unique key.
Route::post('/mark', function () {
    if (!Illuminate\Support\Facades\DB::table('marks')->where('name', 'a')->exists()) {
        Illuminate\Support\Facades\DB::table('marks')->insert(['name' => 'a']);
    }
    return 'ok';
})->withoutMiddleware('throttle:api');
