<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        Product::factory()->count(3)->create();
        Product::factory()->outOfStock()->create(['sku' => 'GONE-1']);
    }
}
