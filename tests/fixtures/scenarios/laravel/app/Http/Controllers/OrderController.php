<?php

namespace App\Http\Controllers;

use App\Events\OrderPlaced;
use App\Http\Requests\PlaceOrderRequest;
use App\Jobs\ChargeOrder;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    /** The worker can take the job before the transaction commits. */
    public function store(PlaceOrderRequest $request): JsonResponse
    {
        $order = DB::transaction(function () use ($request) {
            $order = Order::create($request->validated());
            OrderPlaced::dispatch($order);
            ChargeOrder::dispatch($order, withKey: true);

            return $order;
        });

        return response()->json($order, 201);
    }

    public function storeAfterCommit(PlaceOrderRequest $request): JsonResponse
    {
        $order = DB::transaction(function () use ($request) {
            $order = Order::create($request->validated());
            OrderPlaced::dispatch($order);
            ChargeOrder::dispatch($order, withKey: true)->afterCommit();

            return $order;
        });

        return response()->json($order, 201);
    }
}
