@props(['device'])
@php([$word, $colour] = $device->condition())
<span class="pill {{ $colour }}">{{ $word }}</span>
