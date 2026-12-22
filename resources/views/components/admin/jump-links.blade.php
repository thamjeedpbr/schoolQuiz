{{--
    The row of pill links at the top of a long screen, each jumping to a
    section by its id. $links is anchor => label.
--}}
@props(['links'])

<nav class="flex flex-wrap gap-2 text-sm">
    @foreach ($links as $anchor => $text)
        <a href="#{{ $anchor }}" class="rounded-full border border-slate-300 bg-white px-3 py-1 text-slate-700 hover:bg-slate-50">{{ $text }}</a>
    @endforeach
</nav>
