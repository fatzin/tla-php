<?php
namespace App\Http\Controllers;
use App\Models\{Order, Product, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Hash, Http, RateLimiter, Storage};
class ToolController extends Controller
{
    public function token(Request $request)
    {
        $user = User::where('email', $request->input('email'))->first();
        abort_unless($user && Hash::check((string) $request->input('password'), $user->password), 401);
        return ['token' => $user->createToken('api')->plainTextToken];
    }
    public function total() { return Cache::remember('total', 60, fn () => ['total' => (string) Order::sum('total'), 'count' => Order::count()]); }
    public function locked(int $id)
    {
        $lock = Cache::lock("product-{$id}", 10);
        if (!$lock->get()) { return response()->json(['error' => 'busy'], 423); }
        try { $other = Cache::lock("product-{$id}", 10)->get(); Product::findOrFail($id)->increment('stock'); } finally { $lock->release(); }
        return ['other' => $other, 'again' => Cache::lock("product-{$id}", 10)->get(), 'stock' => Product::find($id)->stock];
    }
    public function coupon()
    {
        $taken = RateLimiter::attempt('coupon', 2, fn () => 'yours', 60);
        return response()->json(['got' => $taken, 'left' => RateLimiter::remaining('coupon', 2)], $taken ? 200 : 429);
    }
    public function rate(Request $request)
    {
        $answer = Http::withHeaders(['X-Key' => 'k'])->timeout(3)->get('http://127.0.0.1:8099/rate', ['of' => $request->query('of', 'eur')]);
        return ['status' => $answer->status(), 'ok' => $answer->successful(), 'rate' => $answer->json('rate')];
    }
    public function upload(Request $request)
    {
        Storage::put('notes/' . $request->query('n') . '.txt', $request->getContent());
        return ['size' => Storage::size('notes/' . $request->query('n') . '.txt'), 'all' => Storage::files('notes')];
    }
    public function tags()
    {
        $first = Cache::add('once', 1, 60);
        Cache::increment('once', 2);
        Cache::put('many', collect([1, 2])->map(fn ($n) => $n * 2), 60);
        Cache::forever('kept', ['a' => now()]);
        return ['first' => $first, 'again' => Cache::add('once', 1, 60), 'once' => Cache::get('once'), 'kept' => Cache::has('kept'), 'pull' => Cache::pull('many', 'none'), 'after' => Cache::get('many', 'none'), 'flexible' => Cache::flexible('flex', [5, 10], fn () => 'made')];
    }
}
