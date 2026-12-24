{{--
    Tabs across the top of a screen. Each is a link, so a tab has an address of
    its own and survives a reload, a save and the back button. On a phone the row
    scrolls sideways. $tabs is key => [label, url, count].
--}}
@props(['tabs', 'current', 'label'])

<nav aria-label="{{ $label }}" class="-mx-4 overflow-x-auto border-b border-slate-300 px-4 sm:mx-0 sm:px-0">
    <ul class="flex gap-1 text-sm">
        @foreach ($tabs as $key => $tab)
            <li class="shrink-0">
                <a href="{{ $tab['url'] }}" @if ($key === $current) aria-current="page" data-current-tab @endif
                   @class([
                       'block whitespace-nowrap border-b-2 px-3 py-2.5',
                       'border-brand-600 font-medium text-brand-700' => $key === $current,
                       'border-transparent text-slate-600 hover:border-slate-400 hover:text-slate-900' => $key !== $current,
                   ])>
                    {{ $tab['label'] }}@if (($tab['count'] ?? 0) > 0)
                        <span class="ml-1 rounded-full bg-slate-200 px-1.5 py-0.5 text-xs text-slate-700">{{ $tab['count'] }}</span>
                    @endif
                </a>
            </li>
        @endforeach
    </ul>
</nav>
<script>
    // On a phone the open tab may start off the edge of the row.
    document.querySelector('[data-current-tab]')?.scrollIntoView({ block: 'nearest', inline: 'center' });
</script>
