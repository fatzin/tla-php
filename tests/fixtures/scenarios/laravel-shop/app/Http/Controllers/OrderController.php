<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use TlaPhp\Php\Model;

class OrderController extends Controller
{
    public function __construct(private OrderService $orders)
    {
    }

    public function index(Request $request)
    {
        return OrderResource::collection(Order::with('user')->where('user_id', $request->user()->id)->orderBy('id')->get());
    }

    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return new OrderResource($order->load('items'));
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        Model::record('steps', 'controller');
        $data = $request->validated();
        $order = $this->orders->place(Auth::user(), Product::findOrFail($data['product_id']), $data['quantity']);
        abort_if($order === null, 409, 'Sold out');

        return (new OrderResource($order))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);
        $order->delete();

        return response()->json(null, 204);
    }
}
