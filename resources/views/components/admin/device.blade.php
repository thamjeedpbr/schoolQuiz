@props(['device', 'name' => null, 'userAgent' => null])

{{-- One phone or browser: its icon, what it is, then whatever the caller adds. --}}
<div class="flex items-start gap-3" @if ($userAgent) title="{{ $userAgent }}" @endif>
    <x-admin.device-icon :platform="$device->platform" />
    <div class="min-w-0">
        <p class="text-slate-800">{{ $device->isDetailed() ? $device->title() ?? $name : $name ?? $device->title() ?? '—' }}</p>
        @if ($device->details() !== [])
            <p class="text-xs text-slate-600">{{ implode(' · ', $device->details()) }}</p>
        @endif
        {{ $slot }}
    </div>
</div>
