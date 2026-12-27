<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Feature tests as Laravel projects have them. `tla tests` sends each request that changes something twice at the same time. */
class ShopTest extends TestCase
{
    use RefreshDatabase;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = User::create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret']);
    }

    /** Two of them take the last cup: the page reads the stock and then writes it. */
    public function test_somebody_takes_the_last_one(): void
    {
        $cup = Product::create(['name' => 'cup', 'slug' => 'cup', 'price' => 10, 'stock' => 1]);
        Sanctum::actingAs($this->ana);

        $this->postJson("/api/products/{$cup->id}/take")->assertOk()->assertJson(['left' => 0]);

        $this->assertDatabaseHas('products', ['id' => $cup->id, 'stock' => 0]);
    }

    /** The second request comes after what the test asserts of the first. */
    #[Test]
    public function an_order_is_paid(): void
    {
        Product::create(['name' => 'tea', 'slug' => 'tea', 'price' => 2.5, 'stock' => 3]);

        $this->actingAs($this->ana, 'sanctum')->postJson('/api/orders', ['items' => ['tea' => 2]])->assertCreated();
        $this->postJson('/api/orders/' . Order::sole()->id . '/pay')->assertOk()->assertJsonPath('status', 'paid');

        $this->assertSame(1, Product::sole()->stock);
    }

    /** @return array<string, array{array<string, int>}> */
    public static function provideWrongItems(): array
    {
        return ['nothing' => [[]], 'none' => [['tea' => 0]]];
    }

    /** @param array<string, int> $items */
    #[DataProvider('provideWrongItems')]
    public function test_a_wrong_order_is_refused(array $items): void
    {
        $this->actingAs($this->ana, 'sanctum')->postJson('/api/orders', ['items' => $items])->assertUnprocessable();
    }

    public function test_the_first_page(): void
    {
        $this->get('/about')->assertOk()->assertSee('Ana');
    }
}
