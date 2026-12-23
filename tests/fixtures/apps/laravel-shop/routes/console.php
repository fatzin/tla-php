<?php
use App\Models\Product;
use Illuminate\Support\Facades\{Artisan, Schedule, Schema};

Artisan::command('shop:restock {sku} {--by=1} {--quiet-please}', function (string $sku) {
    $product = Product::where('slug', $sku)->firstOrFail();
    $product->increment('stock', (int) $this->option('by'));
    $this->option('quiet-please') || $this->info("{$product->name}: {$product->stock}");
})->purpose('Adds to the stock of a product');
/** What the database says of its tables. */
Artisan::command('shop:tables {table}', function (string $table) {
    $this->line(json_encode(['has' => Schema::hasTable($table), 'columns' => Schema::getColumns($table), 'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values(), 'foreign' => Schema::getForeignKeys($table)]));
});
Artisan::command('shop:list', fn () => $this->line(json_encode([Schema::getTableListing(schemaQualified: false), Schema::hasTable('nothing'), Schema::hasColumns('users', ['email', 'points']), Schema::hasColumn('users', 'nothing'), Schema::hasIndex('orders', ['user_id', 'status'])])));
Schedule::command('shop:report')->daily();
