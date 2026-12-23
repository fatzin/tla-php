<?php
namespace App\Http\Controllers;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\View\View;
class PageController extends Controller
{
    public function home(): View { return view('home', ['products' => Product::orderBy('name')->get()]); }
    public function me(Request $request) { return ['who' => $request->user()->email, 'visits' => $request->session()->get('visits')]; }
    public function visits(Request $request) { return response()->json($request->session()->get('visits'))->cookie('seen', 'yes', 10); }
}
