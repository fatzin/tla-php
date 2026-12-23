@extends('layout')
@section('content')
@foreach ($cart as $slug => $count)
<p>{{ $slug }}: {{ $count }}</p>
@endforeach
@unless ($cart)
<p>Empty</p>
@endunless
@endsection
