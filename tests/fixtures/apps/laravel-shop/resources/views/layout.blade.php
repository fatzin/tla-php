<!doctype html>
<title>@yield('title', 'Shop') - {{ $shop }}</title>
@if (session('status'))
<p class="status">{{ session('status') }}</p>
@endif
@auth
<form method="post" action="/logout">@csrf<button>Log out {{ auth()->user()->name }}</button></form>
@else
<a href="{{ route('login') }}">Log in</a>
@endauth
@yield('content')
@stack('scripts')
