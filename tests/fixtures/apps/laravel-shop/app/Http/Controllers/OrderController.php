<?php
namespace App\Http\Controllers;
use App\Actions\PlaceOrder;
use App\Http\Requests\StoreOrder;
use App\Jobs\SendReceipt;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class OrderController extends Controller
{
    public function index(Request $request) { return $request->user()->orders()->with('lines.product')->latest('id')->get(); }
    public function store(StoreOrder $request, PlaceOrder $place) { return response()->json($place($request->user(), $request->validated('items'))->load('lines'), 201); }
    public function show(Order $order) { $this->authorize('view', $order); return $order->load('lines'); }
    public function destroy(Order $order) { $this->authorize('view', $order); $order->delete(); return response()->noContent(); }
    public function pay(Order $order)
    {
        $this->authorize('view', $order);
        DB::transaction(function () use ($order) {
            $fresh = Order::lockForUpdate()->findOrFail($order->id);
            abort_if($fresh->status !== 'new', 422, 'Already paid');
            $fresh->update(['status' => 'paid', 'paid_at' => now()]);
            SendReceipt::dispatch($fresh)->afterCommit();
        });
        return $order->refresh();
    }
}
