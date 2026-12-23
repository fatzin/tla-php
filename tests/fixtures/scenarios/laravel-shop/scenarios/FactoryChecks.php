<?php

namespace Scenarios;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use App\Observers\ProductObserver;
use Database\Factories\ProductFactory;
use Database\Factories\UserFactory;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\DB;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers/FactoryChecks.json.
// Faker makes random data, so the checks look at counts, keys, types and shapes, never at a made-up value.
// One class for each check: the cost of a run grows with the square of the steps of a process.

#[Scenario]
final class FactoryMakeAndCreate
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $made = User::factory()->make();
        $created = User::factory()->create();
        $keys = array_keys($created->getAttributes());
        sort($keys);

        return [
            'made class' => $made::class,
            'made exists' => $made->exists,
            'made id' => $made->id,
            'rows after make and create' => User::count(),
            'created exists' => $created->exists,
            'created id' => $created->id,
            'created recently' => $created->wasRecentlyCreated,
            'attribute names' => $keys,
            'verified is a date' => $created->email_verified_at instanceof \DateTimeInterface,
            'password is hashed' => $created->password !== 'password' && strlen($created->password) > 20,
            'email looks right' => str_contains($created->email, '@'),
            'unverified state' => User::factory()->unverified()->create()->email_verified_at,
            'timestamps' => $created->created_at !== null && $created->updated_at !== null,
        ];
    }
}

#[Scenario]
final class FactoryCounts
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $three = User::factory()->count(3)->create();
        $none = User::factory()->count(0)->create();
        $null = User::factory()->count(null)->make();
        $madeMany = User::factory()->count(2)->make();
        $many = Product::factory()->count(2)->make();

        return [
            'class of three' => $three::class,
            'ids' => $three->pluck('id')->all(),
            'zero is a collection' => [$none::class, $none->count()],
            'null count is one model' => $null::class,
            'made many' => [$madeMany::class, $madeMany->count(), $madeMany->first()->exists],
            'users' => User::count(),
            'unsaved products' => [$many::class, Product::count()],
            'createOne' => User::factory()->count(5)->createOne()::class,
            'users after createOne' => User::count(),
            'makeOne' => User::factory()->count(5)->makeOne()::class,
            'times' => Team::factory()->times(2)->create()->count(),
        ];
    }
}

#[Scenario]
final class FactoryOverrides
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $product = Product::factory()->create(['stock' => 7, 'name' => 'Lamp']);
        $closure = Product::factory()->state(fn (array $attributes) => ['stock' => $attributes['stock'] + 1000])->create();
        $later = Product::factory()->state(['stock' => 1])->state(['stock' => 2])->create();
        $set = Product::factory()->set('stock', 9)->create();
        $states = Product::factory()->inactive()->outOfStock()->create();

        return [
            'override' => [$product->stock, $product->name],
            'closure sees the definition' => $closure->stock > 1000,
            'the last state wins' => $later->stock,
            'set' => $set->stock,
            'two states' => [$states->active, $states->stock],
            'price is text from the cast' => is_string($product->fresh()->price),
            'in the table' => DB::table('products')->where('name', 'Lamp')->value('stock'),
            'model classes' => [get_class(Product::factory()), get_class(Product::factory()->inactive())],
        ];
    }
}

#[Scenario]
final class FactorySequences
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $names = Product::factory()->count(5)->sequence(['name' => 'A'], ['name' => 'B'], ['name' => 'C'])->create()->pluck('name')->all();
        $withIndex = Product::factory()->count(3)->sequence(fn (Sequence $sequence) => ['stock' => $sequence->index * 10])->create()->pluck('stock')->all();
        $each = Product::factory()->forEachSequence(['stock' => 3], ['stock' => 4])->create();
        $cross = Product::factory()->count(4)->crossJoinSequence([['stock' => 1], ['stock' => 2]], [['active' => true], ['active' => false]])->create();

        return [
            'cycling' => $names,
            'index' => $withIndex,
            'forEachSequence' => [$each::class, $each->pluck('stock')->all()],
            'cross join' => $cross->map(fn ($product) => [$product->stock, $product->active])->all(),
        ];
    }
}

#[Scenario]
final class FactoryBelongsTo
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $team = Team::factory()->create();
        $one = User::factory()->for($team)->create();
        $viaFactory = User::factory()->for(Team::factory())->create();
        $shared = User::factory()->count(3)->for(Team::factory())->create();
        $named = Order::factory()->for(User::factory(), 'user')->create();
        $magic = User::factory()->forTeam(['name' => 'Magic'])->create();
        $default = Order::factory()->create();
        $inline = Order::factory()->count(2)->create();

        return [
            'the given model' => $one->team_id === $team->id,
            'a factory makes a parent' => $viaFactory->team_id !== $team->id && $viaFactory->team_id !== null,
            'three share one parent' => $shared->pluck('team_id')->unique()->count(),
            'named relationship' => $named->user_id !== null,
            'magic for with attributes' => Team::find($magic->team_id)->name,
            'a definition with a factory makes its own row' => [$default->user_id !== null, $inline->pluck('user_id')->unique()->count()],
            'teams' => Team::count(),
            'users' => User::count(),
        ];
    }
}

#[Scenario]
final class FactoryHasMany
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $team = Team::factory()->has(User::factory()->count(2))->create();
        $magic = Team::factory()->hasUsers(3)->create();
        $withState = User::factory()->hasOrders(2, ['status' => 'paid'])->create();
        $closure = User::factory()->hasOrders(1, fn (array $attributes, User $user) => ['total_cents' => 5])->create();
        $items = Order::factory()->has(OrderItem::factory()->count(2)->state(['quantity' => 4]), 'items')->create();
        $sequence = User::factory()->hasOrders(['status' => 'a'], ['status' => 'b'])->create();

        return [
            'has' => $team->users()->count(),
            'hasUsers' => $magic->users()->count(),
            'hasOrders with attributes' => $withState->orders->pluck('status')->all(),
            'a closure state gets the parent' => $closure->orders->pluck('total_cents')->all(),
            'items of an order' => [$items->items()->count(), $items->items()->pluck('quantity')->all()],
            'two arrays are a sequence' => $sequence->orders()->orderBy('id')->pluck('status')->all(),
            'users' => User::count(),
            'relation is not loaded by the factory' => $team->relationLoaded('users'),
            'orders' => Order::count(),
        ];
    }
}

#[Scenario]
final class FactoryAttached
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $product = Product::factory()->hasAttached(Tag::factory()->count(2), ['weight' => 5])->create();
        $magic = Product::factory()->hasTags(3)->create();
        $existing = Tag::factory()->create();
        $given = Product::factory()->hasAttached($existing, ['weight' => 8], 'tags')->create();
        $sequence = Product::factory()->hasAttached(Tag::factory()->count(2), [['weight' => 1], ['weight' => 2]])->create();

        return [
            'attached' => [$product->tags()->count(), $product->tags->pluck('pivot.weight')->all()],
            'hasTags' => [$magic->tags()->count(), $magic->tags->pluck('pivot.weight')->all()],
            'a model that exists' => [$given->tags->pluck('id')->all() === [$existing->id], $given->tags->first()->pivot->weight],
            'a sequence of pivots' => $sequence->tags()->orderBy('tags.id')->get()->pluck('pivot.weight')->all(),
            'tags' => Tag::count(),
            'pivot rows' => DB::table('product_tag')->count(),
        ];
    }
}

#[Scenario]
final class FactoryCallbacks
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $log = [];
        $factory = Product::factory()
            ->afterMaking(function (Product $product) use (&$log) { $log[] = 'made ' . ($product->exists ? 'saved' : 'unsaved'); })
            ->afterCreating(function (Product $product) use (&$log) { $log[] = 'created ' . ($product->exists ? 'saved' : 'unsaved'); });
        $factory->make();
        $afterMake = $log;
        $factory->count(2)->create();
        $withParent = [];
        $team = Team::factory()->has(User::factory()->afterCreating(function (User $user, $parent) use (&$withParent) { $withParent[] = $parent::class; }))->create();
        $none = [];
        Product::factory()->afterCreating(function () use (&$none) { $none[] = 1; })->withoutAfterCreating()->create();

        return ['after make' => $afterMake, 'after two creates' => $log, 'the parent is given' => $withParent, 'without' => $none];
    }
}

#[Scenario]
final class FactoryNested
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $item = OrderItem::factory()->create();
        $count = [User::count(), Order::count(), Product::count(), OrderItem::count()];
        $without = Order::factory()->withoutParents()->make();

        return ['an item makes an order, a user and a product' => $count, 'withoutParents' => $without->user_id, 'item ids' => [$item->order_id, $item->product_id]];
    }
}

#[Scenario]
final class FactoryRecycled
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $user = User::factory()->create();
        Order::factory()->count(3)->recycle($user)->create();
        $orders = Order::pluck('user_id')->unique()->all();
        $first = User::factory()->create();
        $second = User::factory()->create();
        Order::factory()->count(4)->recycle(collect([$first, $second]))->create();

        return ['one user for three orders' => [$orders === [$user->id], User::count()], 'two users to choose from' => User::count()];
    }
}

#[Scenario]
final class FactoryEvents
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        Product::observe(ProductObserver::class);
        Product::factory()->create(['sku' => 'S-1']);
        Product::factory()->createQuietly(['sku' => 'S-2']);
        Product::factory()->count(2)->createManyQuietly([['sku' => 'S-3'], ['sku' => 'S-4']]);
        $log = Model::recorded('observer');

        return ['observer log' => $log, 'rows' => Product::count()];
    }
}

#[Scenario]
final class FactorySoftDeletes
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $gone = Product::factory()->trashed()->create();
        $stays = Product::factory()->create();

        return ['trashed' => [$gone->trashed(), Product::count(), Product::withTrashed()->count()], 'stays' => $stays->trashed()];
    }
}

#[Scenario]
final class FactoryUnique
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $users = User::factory()->count(30)->create();
        $teams = Team::factory()->count(10)->create();
        $tags = Tag::factory()->count(10)->create();
        $products = Product::factory()->count(10)->create();

        return [
            'distinct emails' => $users->pluck('email')->unique()->count(),
            'distinct team names' => $teams->pluck('name')->unique()->count(),
            'distinct tags' => $tags->pluck('name')->unique()->count(),
            'distinct skus' => $products->pluck('sku')->unique()->count(),
        ];
    }
}

#[Scenario]
final class FactoryForms
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $count = Product::factory(3)->create();
        $state = Product::factory(['stock' => 5])->create();
        $both = Product::factory(2, ['stock' => 7])->create();
        $closure = Product::factory(fn () => ['stock' => 6])->create();
        $direct = ProductFactory::new()->count(2)->create();
        $new = ProductFactory::new(['stock' => 11])->create();
        $times = UserFactory::times(2)->create();

        return [
            'count' => $count->count(),
            'state' => $state->stock,
            'count and state' => [$both->count(), $both->pluck('stock')->all()],
            'closure' => $closure->stock,
            'direct' => $direct->count(),
            'new with attributes' => $new->stock,
            'times' => $times->count(),
            'model of a factory' => (new ProductFactory())->modelName(),
        ];
    }
}

#[Scenario]
final class FactoryErrors
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        return [
            'a method that does not exist' => H::m(fn () => User::factory()->unknown()),
            'a column that is not there' => H::t(fn () => Product::factory()->create(['nothing' => 1])),
            'a duplicate' => H::t(fn () => Product::factory()->count(2)->create(['sku' => 'SAME'])),
            'rows after the duplicate' => Product::count(),
            'null in a column' => H::t(fn () => Product::factory()->create(['name' => null])),
        ];
    }
}

#[Scenario]
final class FactorySeeders
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        (new DatabaseSeeder())->run();
        $first = [User::count(), Product::count(), Product::where('sku', 'GONE-1')->value('stock')];
        $viaCall = new class extends \Illuminate\Database\Seeder {
            public function run(): void
            {
                $this->callOnce(\Database\Seeders\ProductSeeder::class);
                $this->callOnce([\Database\Seeders\NothingSeeder::class, \Database\Seeders\NothingSeeder::class]);
            }
        };
        $viaCall->run();


        return [
            'database seeder' => $first,
            'call and callOnce' => Product::count(),
            'the same seeder again breaks the unique sku' => H::t(fn () => (new DatabaseSeeder())->call(\Database\Seeders\ProductSeeder::class)),
            'call gives the seeder' => H::t(fn () => (new \Database\Seeders\NothingSeeder())->call(\Database\Seeders\NothingSeeder::class)::class),
        ];
    }
}

#[Scenario]
final class FactoryRaw
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $raw = Product::factory()->raw(['stock' => 4]);
        $many = Product::factory()->count(2)->raw();
        $nested = Order::factory()->raw();
        $keys = array_keys($raw);
        sort($keys);

        return ['keys' => $keys, 'stock' => $raw['stock'], 'many' => [count($many), array_is_list($many)], 'users made by a nested factory' => User::count(), 'nested id' => is_int($nested['user_id'])];
    }
}

#[Scenario]
final class FactoryWhen
{
    #[Process]
    public function run(): void
    {
        H::answer($this->check());
    }

    private function check(): array
    {
        $on = Product::factory()->when(true, fn ($factory) => $factory->state(['stock' => 3]))->create();
        $off = Product::factory()->state(['stock' => 4])->when(false, fn ($factory) => $factory->state(['stock' => 3]))->create();
        $otherwise = Product::factory()->when(false, fn ($factory) => $factory->state(['stock' => 3]), fn ($factory) => $factory->state(['stock' => 8]))->create();
        $unless = Product::factory()->unless(false, fn ($factory) => $factory->state(['stock' => 2]))->create();

        return ['when true' => $on->stock, 'when false' => $off->stock, 'default' => $otherwise->stock, 'unless' => $unless->stock];
    }
}
