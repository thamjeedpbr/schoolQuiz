{{-- What students see: the uploaded image, else the emoji. --}}
@if ($badge->iconUrl())
    <img src="{{ $badge->iconUrl() }}" alt="" class="h-8 w-8 object-contain">
@else
    <span class="text-xl leading-8">{{ $badge->icon ?? '—' }}</span>
@endif
