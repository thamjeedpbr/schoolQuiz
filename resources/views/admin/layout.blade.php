{{--
    The admin shell. Every panel screen extends this, so navigation, flash
    messages and the page heading are defined once.
--}}
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Admin') &middot; {{ config('app.name') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('logo/favicon.png') }}">
    @fonts
    @vite(['resources/css/app.css'])
</head>
<body class="h-full bg-slate-100 text-slate-800">

{{-- Below lg the menu is off-canvas: this bar opens it. Stacking all of it
     above the page pushed the content of every screen a thousand pixels down. --}}
<div class="sticky top-0 z-30 flex items-center gap-3 bg-slate-900 px-4 py-2.5 lg:hidden">
    <button type="button" id="nav-open" aria-controls="admin-nav" aria-expanded="false"
            class="-ml-1 rounded p-1.5 text-slate-300 hover:bg-slate-800 hover:text-white">
        <svg viewBox="0 0 20 20" fill="currentColor" class="size-6" aria-hidden="true">
            <path fill-rule="evenodd" d="M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5.25a.75.75 0 0 1 .75-.75h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 10Zm.75 4.5a.75.75 0 0 0 0 1.5h14.5a.75.75 0 0 0 0-1.5H2.75Z" clip-rule="evenodd"/>
        </svg>
        <span class="sr-only">Open menu</span>
    </button>
    <a href="{{ route('admin.dashboard') }}">
        <img src="{{ asset('logo/logo-mark-dark.png') }}" alt="{{ config('app.name') }}" class="h-6 w-auto">
    </a>
</div>

<div id="nav-backdrop" hidden class="fixed inset-0 z-40 bg-slate-900/50 lg:hidden"></div>

<div class="min-h-full lg:flex">

    {{-- Sidebar: a drawer on small screens, pinned beside the page on large
         ones so it stays in reach however far down a long listing you are. --}}
    <aside id="admin-nav"
           class="fixed inset-y-0 left-0 z-50 flex w-64 -translate-x-full flex-col overflow-y-auto bg-slate-900 text-slate-300 transition-transform duration-200
                  data-[open]:translate-x-0
                  lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:shrink-0 lg:translate-x-0 lg:transition-none">
        <div class="flex items-center justify-between px-5 py-4 border-b border-slate-800">
            <div>
            {{-- The mark, not the full lockup: "LEARNING" under it is unreadable
                 at sidebar size. The dark-background artwork, whose white cap
                 shows on this panel where the purple one would vanish. --}}
            <a href="{{ route('admin.dashboard') }}" class="block">
                <img src="{{ asset('logo/logo-mark-dark.png') }}" alt="{{ config('app.name') }}"
                     class="h-7 w-auto">
            </a>
            <p class="text-xs text-slate-500 mt-1.5">Admin panel</p>
            </div>
            <button type="button" id="nav-close"
                    class="rounded p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white lg:hidden">
                <svg viewBox="0 0 20 20" fill="currentColor" class="size-5" aria-hidden="true">
                    <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/>
                </svg>
                <span class="sr-only">Close menu</span>
            </button>
        </div>

        {{-- The exam category every scoped screen shows. Each category is its own
             track, so the panel works on one at a time. --}}
        @if ($workingCategoryChoices->isNotEmpty())
            <form method="POST" action="{{ route('admin.working-category') }}" class="px-5 py-3 border-b border-slate-800">
                @csrf
                <label for="working-category" class="block text-[11px] uppercase tracking-wide text-slate-500">Working on</label>
                <select id="working-category" name="exam_category_id" onchange="this.form.submit()"
                        class="mt-1 w-full rounded border-slate-700 bg-slate-800 text-sm text-white">
                    @foreach ($workingCategoryChoices as $choice)
                        <option value="{{ $choice->id }}" @selected($choice->id === $workingCategory?->id)>
                            {{ $choice->translate('name') }}
                        </option>
                    @endforeach
                </select>
                <noscript><button type="submit" class="mt-2 text-xs text-slate-300 underline">Switch</button></noscript>
            </form>
        @endif

        <nav class="flex-1 p-3 space-y-6 text-sm">
            @foreach ($adminNav as $section => $links)
                @php
                    // A link may name an ability (or [ability, model]); hide it from anyone without it,
                    // and the whole section when nothing in it is left.
                    $links = array_filter($links, fn (array $link): bool => ! isset($link['can']) || (bool) auth()->user()?->can(...(array) $link['can']));
                @endphp
                @continue($links === [])
                <div>
                    <p class="px-2 pb-1 text-[11px] uppercase tracking-wide text-slate-500">{{ $section }}</p>
                    @foreach ($links as $link)
                        @php $active = request()->routeIs($link['active']); @endphp
                        <a href="{{ route($link['route']) }}" @if ($active) aria-current="page" @endif
                           class="block rounded px-2 py-1.5 {{ $active ? 'bg-slate-700 text-white' : 'hover:bg-slate-800 hover:text-white' }}">
                            {{ $link['label'] }}
                            @if (isset($link['badge']) && ($badge = ($link['badge'])()) > 0)
                                <span class="ml-1 rounded-full bg-rose-500 px-1.5 py-0.5 text-[11px] font-semibold text-white">{{ $badge }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endforeach
        </nav>

        <div class="p-3 mt-4 border-t border-slate-800 text-sm">
            <p class="px-2 text-slate-400 truncate">{{ auth()->user()?->name }}</p>
            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button type="submit" class="mt-1 w-full text-left rounded px-2 py-1.5 hover:bg-slate-800 hover:text-white">
                    Sign out
                </button>
            </form>
        </div>
    </aside>

    {{-- Main --}}
    <main class="flex-1 min-w-0">
        {{-- Heading and actions stack on narrow screens; the buttons wrap as
             whole buttons and never break their own label across lines. --}}
        <header class="bg-white border-b border-slate-200 px-4 py-4 sm:px-6 flex flex-col gap-3 xl:flex-row xl:items-start xl:justify-between xl:gap-6">
            <div class="min-w-0">
                <h1 class="text-lg font-semibold text-slate-900">@yield('heading', 'Admin')</h1>
                @hasSection('subheading')
                    <p class="text-sm text-slate-500 max-w-3xl">@yield('subheading')</p>
                @endif
            </div>
            @hasSection('actions')
                <div class="flex flex-wrap items-center gap-2 xl:shrink-0 xl:justify-end *:whitespace-nowrap">@yield('actions')</div>
            @endif
        </header>

        <div class="admin-content p-4 sm:p-6 space-y-4">
            @if (session('status'))
                <div data-flash class="flex items-start justify-between gap-3 rounded border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
                    <span>{{ session('status') }}</span>
                    <button type="button" data-flash-close class="-my-0.5 shrink-0 rounded p-0.5 text-emerald-700 hover:bg-emerald-100" title="Dismiss">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="size-4" aria-hidden="true">
                            <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/>
                        </svg>
                        <span class="sr-only">Dismiss</span>
                    </button>
                </div>
            @endif

            @if ($errors->any())
                <div class="rounded border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800">
                    <p class="font-medium">Please fix the following:</p>
                    <ul class="mt-1 list-disc list-inside space-y-0.5">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @yield('content')
        </div>
    </main>
</div>

<script>
    (function () {
        // The drawer menu below lg.
        const nav = document.getElementById('admin-nav');
        const backdrop = document.getElementById('nav-backdrop');
        const opener = document.getElementById('nav-open');

        function setOpen(open) {
            nav.toggleAttribute('data-open', open);
            backdrop.hidden = !open;
            opener.setAttribute('aria-expanded', String(open));
            document.body.classList.toggle('overflow-hidden', open);
        }

        opener.addEventListener('click', function () { setOpen(true); });
        document.getElementById('nav-close').addEventListener('click', function () { setOpen(false); });
        backdrop.addEventListener('click', function () { setOpen(false); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });

        // On a desktop the current link may sit below the fold of the pinned menu.
        nav.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest' });

        document.querySelectorAll('[data-flash-close]').forEach(function (button) {
            button.addEventListener('click', function () { button.closest('[data-flash]').remove(); });
        });

        /*
         * Filter forms (data-filters) fold behind a button on phones, where nine
         * stacked dropdowns would otherwise fill the screen before any results.
         * Open by default when a filter is already applied, so the editor can
         * see why the list is short. Always open from sm up.
         */
        document.querySelectorAll('form[data-filters]').forEach(function (form) {
            const active = [...new FormData(form).entries()]
                .filter(function ([name, value]) { return value !== '' && name !== 'per_page' && name !== 'page'; })
                .length;

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'sm:hidden flex w-full items-center justify-between rounded border border-slate-200 bg-white px-4 py-2.5 text-sm font-medium text-slate-700 shadow-sm';
            toggle.innerHTML = '<span>Filters' + (active ? ' <span class="ml-1 rounded-full bg-slate-800 px-1.5 text-xs text-white">' + active + '</span>' : '') + '</span><span aria-hidden="true">▾</span>';

            form.before(toggle);
            form.classList.add('max-sm:data-[folded]:hidden');
            form.toggleAttribute('data-folded', active === 0);
            toggle.setAttribute('aria-expanded', String(active > 0));

            toggle.addEventListener('click', function () {
                const folded = form.toggleAttribute('data-folded');
                toggle.setAttribute('aria-expanded', String(!folded));
            });
        });
    })();
</script>
</body>
</html>
