@props(['kind' => 'none'])
<div {{ $attributes->merge(['class' => "note {$kind}"]) }}>{{ $slot }}</div>
