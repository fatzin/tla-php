@extends('layout')
@section('content')
<form method="post" action="/login">
    @csrf
    <input name="email" value="{{ old('email') }}">@error('email')<em>{{ $message }}</em>@enderror
    <input name="password" type="password">@error('password')<em>{{ $message }}</em>@enderror
</form>
@endsection
