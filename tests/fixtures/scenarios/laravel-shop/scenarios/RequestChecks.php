<?php

namespace Scenarios;

use App\Http\Controllers\OrderController;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;

// Each check runs in Laravel too; what it answers there is in answers/RequestChecks.json.
// A request reaches a controller as a route sends it: it is made from the request of the application, and checked when the container gives it.

/** Makes the request of the application and calls the controller method as a route does. */
function sendThrough(string $method, array $data, string $uri = '/orders', string $verb = 'POST'): mixed
{
    app()->instance('request', Request::create($uri, $verb, $data));

    return app()->call([app(OrderController::class), $method]);
}

#[Scenario]
final class RequestOrdered
{
    #[Process]
    public function run(): void
    {
        Product::factory()->create(['stock' => 3, 'price' => 2.5]);
        Auth::login(User::factory()->create());
        $response = sendThrough('store', ['product_id' => 1, 'quantity' => '2']);
        H::answer([
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getContent(), true),
            'steps in order' => Model::recorded('steps'),
            'stock' => Product::find(1)->stock,
            'orders' => Order::count(),
        ]);
    }
}

#[Scenario]
final class RequestInvalid
{
    #[Process]
    public function run(): void
    {
        Product::factory()->create(['stock' => 3]);
        Auth::login(User::factory()->create());
        $seen = [];
        foreach ([['product_id' => 1, 'quantity' => 9], ['product_id' => 99, 'quantity' => 1], ['quantity' => 'x'], ['product_id' => 1, 'quantity' => 1, 'note' => str_repeat('n', 21)], ['product_id' => 1, 'quantity' => 4]] as $data) {
            Model::record('steps', '--');
            try {
                sendThrough('store', $data);
                $seen[] = 'passed';
            } catch (\Illuminate\Validation\ValidationException $error) {
                $seen[] = [$error::class, $error->status, $error->errors(), $error->getMessage()];
            }
        }
        H::answer(['seen' => $seen, 'steps' => Model::recorded('steps'), 'orders' => Order::count()]);
    }
}

#[Scenario]
final class RequestUnauthorized
{
    #[Process]
    public function run(): void
    {
        Product::factory()->create(['stock' => 3]);
        Auth::login(User::factory()->unverified()->create());
        $outcome = H::t(fn () => sendThrough('store', ['product_id' => 1, 'quantity' => 1]));
        $message = H::m(fn () => sendThrough('store', ['product_id' => 1, 'quantity' => 1]));
        Auth::logout();
        $guest = H::t(fn () => sendThrough('store', ['product_id' => 1, 'quantity' => 1]));
        H::answer(['outcome' => $outcome, 'message' => $message, 'guest' => $guest, 'steps' => array_values(array_unique(Model::recorded('steps'))), 'orders' => Order::count()]);
    }
}

#[Scenario]
final class RequestSoldOut
{
    #[Process]
    public function run(): void
    {
        Product::factory()->create(['stock' => 0]);
        Auth::login(User::factory()->create());
        $error = null;
        try {
            sendThrough('store', ['product_id' => 1, 'quantity' => 1]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $error = ['validation', $e->errors()];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $error = ['http', $e->getStatusCode(), $e->getMessage()];
        }
        H::answer(['error' => $error, 'steps' => Model::recorded('steps')]);
    }
}

#[Scenario]
final class ControllerPolicies
{
    #[Process]
    public function run(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = Order::factory()->for($owner)->create(['total_cents' => 1250, 'status' => 'paid']);
        Auth::login($other);
        $denied = H::m(fn () => app()->call([app(OrderController::class), 'show'], ['order' => $order]));
        Auth::login($owner);
        $shown = app()->call([app(OrderController::class), 'show'], ['order' => $order]);
        $deleted = app()->call([app(OrderController::class), 'destroy'], ['order' => $order, 'request' => Request::create('/')]);
        H::answer(['denied' => $denied, 'shown' => $shown->resolve(), 'deleted' => [$deleted->getStatusCode(), Order::count()]]);
    }
}

#[Scenario]
final class ResourcesShape
{
    #[Process]
    public function run(): void
    {
        $user = User::factory()->create(['name' => 'Ana']);
        $order = Order::factory()->for($user)->create(['total_cents' => 1999]);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $plain = (new OrderResource($order))->resolve($request);
        $loaded = (new OrderResource(Order::with(['user'])->find($order->id)))->resolve($request);
        $collection = OrderResource::collection(Order::with('user')->get());
        $response = $collection->response($request);
        H::answer([
            'not loaded' => array_keys($plain),
            'loaded' => $loaded['customer'] instanceof \Illuminate\Http\Resources\Json\JsonResource ? $loaded['customer']->resolve($request) : $loaded['customer'],
            'keys with a relation' => array_keys($loaded),
            'json' => json_decode(json_encode(new OrderResource($order)), true) === null ? null : array_keys(json_decode(json_encode(new OrderResource($order)), true)),
            'collection' => [$collection::class, count($collection->resolve($request))],
            'response' => [$response->getStatusCode(), array_keys($response->getData(true))],
            'when is dropped' => array_key_exists('secret', $plain),
            'when for the admin' => (function () use ($order) { $admin = User::factory()->create(['email' => 'admin@example.com']); $request = Request::create('/'); $request->setUserResolver(fn () => $admin); return (new OrderResource($order))->resolve($request)['secret']; })(),
        ]);
    }
}
