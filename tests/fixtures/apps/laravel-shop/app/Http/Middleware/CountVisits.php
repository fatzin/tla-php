<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class CountVisits
{
    public function handle(Request $request, Closure $next) { $request->session()->increment('visits'); return $next($request); }
}
