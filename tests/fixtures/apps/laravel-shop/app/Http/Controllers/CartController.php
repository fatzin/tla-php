<?php
namespace App\Http\Controllers;
use App\Actions\PlaceOrder;
use App\Models\Product;
use Illuminate\Http\Request;
class CartController extends Controller
{
    public function show(Request $request) { return view('cart', ['cart' => $request->session()->get('cart', [])]); }
    public function add(Request $request, Product $product)
    {
        $request->session()->increment("cart.{$product->slug}");
        return back()->with('status', "Added {$product->name}");
    }
    public function checkout(Request $request, PlaceOrder $place)
    {
        $order = $place($request->user(), $request->session()->pull('cart', []));
        return to_route('home')->with('status', "Order {$order->id}");
    }
}
