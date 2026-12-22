@props(['platform' => null])

{{-- The Android robot, the Apple mark, a globe for a browser, a plain device otherwise. --}}
@php
    $colour = match ($platform) {
        \App\Enums\DevicePlatform::Android => 'bg-emerald-50 text-emerald-600',
        \App\Enums\DevicePlatform::Ios => 'bg-slate-100 text-slate-800',
        \App\Enums\DevicePlatform::Web => 'bg-sky-50 text-sky-600',
        default => 'bg-slate-100 text-slate-500',
    };
    $label = $platform?->label() ?? 'Unknown device';
@endphp

<span title="{{ $label }}" {{ $attributes->class(['inline-flex size-8 shrink-0 items-center justify-center rounded-full', $colour]) }}>
    @switch($platform)
        @case(\App\Enums\DevicePlatform::Android)
            <svg viewBox="0 0 24 24" class="size-5" role="img" aria-label="{{ $label }}">
                <path fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" d="m6.5 5.5 2 3.4m9-3.4-2 3.4" />
                <path fill="currentColor" fill-rule="evenodd" d="M2 18a10 10 0 0 1 20 0H2Zm5.5-3.2a1.1 1.1 0 1 0 0-2.2 1.1 1.1 0 0 0 0 2.2Zm9 0a1.1 1.1 0 1 0 0-2.2 1.1 1.1 0 0 0 0 2.2Z" />
            </svg>
            @break
        @case(\App\Enums\DevicePlatform::Ios)
            <svg viewBox="0 0 24 24" fill="currentColor" class="size-4" role="img" aria-label="{{ $label }}">
                <path d="M12.152 6.896c-.948 0-2.415-1.078-3.96-1.04-2.04.027-3.91 1.183-4.961 3.014-2.117 3.675-.546 9.103 1.519 12.09 1.013 1.454 2.208 3.09 3.792 3.039 1.52-.065 2.09-.987 3.935-.987 1.831 0 2.35.987 3.96.948 1.637-.026 2.676-1.48 3.676-2.948 1.156-1.688 1.636-3.325 1.662-3.415-.039-.013-3.182-1.221-3.22-4.857-.026-3.04 2.48-4.494 2.597-4.559-1.429-2.09-3.623-2.324-4.39-2.376-2-.156-3.675 1.09-4.61 1.09zM15.53 3.83c.843-1.012 1.4-2.427 1.245-3.83-1.207.052-2.662.805-3.532 1.818-.78.896-1.454 2.338-1.273 3.714 1.338.104 2.715-.688 3.559-1.701" />
            </svg>
            @break
        @case(\App\Enums\DevicePlatform::Web)
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-5" role="img" aria-label="{{ $label }}">
                <circle cx="12" cy="12" r="9" />
                <path d="M3 12h18M12 3c2.6 2.6 3.8 5.6 3.8 9s-1.2 6.400-3.800 9c-2.600-2.600-3.800-5.600-3.800-9S9.400 5.600 12 3Z" />
            </svg>
            @break
        @default
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="size-5" role="img" aria-label="{{ $label }}">
                <rect x="7" y="3" width="10" height="18" rx="2" />
                <path stroke-linecap="round" d="M11 18h2" />
            </svg>
    @endswitch
</span>
