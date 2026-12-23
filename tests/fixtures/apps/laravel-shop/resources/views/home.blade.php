@extends('layout')
@section('title', 'Home')
@section('content')
<ul>
@forelse ($products as $product)
    <li @class(['last' => $loop->last])>{{ $loop->iteration }}. {{ $product->name }}: @money($product->price) @includeWhen($product->stock < 1, 'sold-out')</li>
@empty
    <li>Nothing</li>
@endforelse
</ul>
<x-note kind="info">Open <b>all</b> day</x-note>
@endsection
@push('scripts')
<script src="/a.js"></script>
@endpush
