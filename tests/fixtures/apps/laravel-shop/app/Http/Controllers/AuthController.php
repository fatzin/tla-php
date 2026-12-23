<?php
namespace App\Http\Controllers;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\Auth;
class AuthController extends Controller
{
    public function show() { return view('login'); }
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required']]);
        if (!Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => __('auth.failed')])->onlyInput('email');
        }
        $request->session()->regenerate();
        return redirect()->intended('/me')->with('status', 'Welcome <b>');
    }
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/');
    }
}
