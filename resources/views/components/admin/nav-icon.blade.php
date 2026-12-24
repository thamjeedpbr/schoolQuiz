{{-- The sidebar's icon for a section, drawn in the text's own colour. --}}
@props(['name'])

@php
    $paths = [
        'Dashboard' => 'M4 4h7v9H4zM13 4h7v5h-7zM13 11h7v9h-7zM4 15h7v5H4z',
        'Content' => 'M12 6c-2-1.5-5-2-8-2v14c3 0 6 .5 8 2 2-1.5 5-2 8-2V4c-3 0-6 .5-8 2zM12 6v14',
        'Schools' => 'M12 4 2.5 9 12 14l9.5-5zM6 11v5c1.5 1.7 3.5 2.5 6 2.5s4.5-.8 6-2.5v-5M21.5 9v6',
        'Students' => 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2.5 20c0-3.500 3-6 6.500-6s6.500 2.500 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.200M18 14.500c2.200.8 3.500 3 3.500 5.500',
        'Reports' => 'M4 4v16h16M8.500 16v-4M12.500 16V8M16.500 16v-6',
        'Selling' => 'M3 6h18v12H3zM3 10h18M7 14.500h4',
        'Gamification' => 'M7 4h10v5a5 5 0 0 1-10 0zM7 5.500H4c0 3 1 4.500 3.300 5M17 5.500h3c0 3-1 4.500-3.300 5M12 14v3.500M8.500 20h7M10 17.500h4',
        'System' => 'M4 7h9M17 7h3M4 17h3M11 17h9M15 9.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5zM9 19.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5z',
    ];
@endphp

<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"
     class="size-5 shrink-0" aria-hidden="true"><path d="{{ $paths[$name] ?? 'M5 12h14' }}"/></svg>
