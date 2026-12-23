<?php
namespace App\Http\Controllers;
use App\Exceptions\SoldOut;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class ProductController extends Controller
{
    public function index(Request $request) { return ProductResource::collection(Product::query()->when($request->query('q'), fn ($query, $q) => $query->where('name', 'like', "%{$q}%"))->orderBy('id')->paginate(2)); }
    public function show(Product $product) { return new ProductResource($product->loadCount('lines')); }
    /** Reads, then writes: two at the same time take the last one twice. */
    public function take(Product $product)
    {
        if ($product->stock < 1) { throw new SoldOut(); }
        $product->stock--;
        $product->save();
        return ['left' => $product->stock];
    }
    public function update(Request $request, Product $product)
    {
        $product->update($request->validate(['name' => 'sometimes|string|max:20', 'price' => 'sometimes|numeric|min:0', 'stock' => ['sometimes', 'integer', 'between:0,100']]));
        return new ProductResource($product);
    }
}
