<?php

namespace Tests\Feature;

use App\Models\Product;
use Tests\TestCase;

/** It has no RefreshDatabase and prepares nothing: its request is refused. */
class PriceTest extends TestCase
{
    public function test_nobody_changes_a_price_without_logging_in(): void
    {
        $this->putJson('/api/products/1', ['price' => 5])->assertUnauthorized();
        $this->assertSame(0, Product::count());
    }
}
