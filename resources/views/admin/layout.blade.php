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
@php
    // The menu this person may use: a link may name an ability (or [ability, model]);
    // it is hidden from anyone without it, and a section with nothing left goes too.
    $navSections = [];
    $here = null;

    foreach ($adminNav as $section => $links) {
        $links = array_filter($links, fn (array $link): bool => ! isset($link['can']) || (bool) auth()->user()?->can(...(array) $link['can']));

        foreach ($links as $i => $link) {
            $links[$i]['current'] = request()->routeIs($link['active']);
            $links[$i]['count'] = isset($link['badge']) ? ($link['badge'])() : 0;
            $here ??= $links[$i]['current'] ? ['section' => $section, 'link' => $link] : null;
        }

        if ($links !== []) {
            $navSections[$section] = $links;
        }
    }
@endphp

<a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-[60] focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-sm focus:shadow-lg">Skip to content</a>

{{-- Below lg the menu is off-canvas: this bar opens it. Stacking all of it
     above the page pushed the content of every screen a thousand pixels down. --}}
<div class="sticky top-0 z-30 flex items-center gap-3 bg-brand-950 px-4 py-2.5 lg:hidden">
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
           class="fixed inset-y-0 left-0 z-50 flex w-64 -translate-x-full flex-col bg-brand-950 text-brand-100/80 transition-transform duration-200
                  data-[open]:translate-x-0
                  lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:shrink-0 lg:translate-x-0 lg:transition-none">
        <div class="flex items-center justify-between px-5 pt-5 pb-4">
            {{-- The mark, not the full lockup: "LEARNING" under it is unreadable
                 at sidebar size. The dark-background artwork, whose white cap
                 shows on this panel where the purple one would vanish. --}}
            <a href="{{ route('admin.dashboard') }}" class="flex items-end gap-2">
                <img src="{{ asset('logo/logo-mark-dark.png') }}" alt="{{ config('app.name') }}" class="h-7 w-auto">
                <span class="text-xs text-brand-200/70">Admin</span>
            </a>
            <button type="button" id="nav-close" class="rounded p-1.5 hover:bg-white/10 hover:text-white lg:hidden">
                <svg viewBox="0 0 20 20" fill="currentColor" class="size-5" aria-hidden="true">
                    <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"/>
                </svg>
                <span class="sr-only">Close menu</span>
            </button>
        </div>

        {{-- The exam category every scoped screen shows. Each category is its own
             track, so the panel works on one at a time. --}}
        @if ($workingCategoryChoices->isNotEmpty())
            <form method="POST" action="{{ route('admin.working-category') }}" class="px-3 pb-3">
                @csrf
                <div class="rounded-lg bg-white/10 px-3 py-2">
                    <label for="working-category" class="block text-xs text-brand-200/80">Working on</label>
                    <select id="working-category" name="exam_category_id" onchange="this.form.submit()"
                            class="-ml-1 w-full bg-transparent py-0.5 text-sm font-semibold text-white *:text-slate-900">
                        @foreach ($workingCategoryChoices as $choice)
                            <option value="{{ $choice->id }}" @selected($choice->id === $workingCategory?->id)>
                                {{ $choice->translate('name') }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <noscript><button type="submit" class="mt-2 text-xs underline">Switch</button></noscript>
            </form>
        @endif

        <div class="px-3 pb-2">
            <label for="nav-search" class="sr-only">Find a screen</label>
            <input type="search" id="nav-search" autocomplete="off" placeholder="Find a screen   /"
                   class="w-full rounded-lg border border-white/15 bg-transparent px-3 py-1.5 text-sm text-white placeholder:text-brand-200/60 focus:border-brand-300 focus:outline-none">
        </div>

        <nav id="nav-links" aria-label="Screens" class="flex-1 overflow-y-auto px-3 pb-4 text-sm">
            @php $onDashboard = request()->routeIs('admin.dashboard'); @endphp
            <a href="{{ route('admin.dashboard') }}" data-nav-link @if ($onDashboard) aria-current="page" @endif
               class="flex items-center gap-2.5 rounded-lg px-2.5 py-2 font-medium {{ $onDashboard ? 'bg-brand-600 text-white' : 'hover:bg-white/10 hover:text-white' }}">
                <x-admin.nav-icon name="Dashboard" /> Dashboard
            </a>

            @foreach ($navSections as $section => $links)
                @php
                    $isHere = ($here['section'] ?? null) === $section;
                    $waiting = array_sum(array_column($links, 'count'));
                @endphp
                {{-- Folded by default except where the daily work is; what somebody
                     opens or folds is remembered in their browser. --}}
                <details data-nav-section="{{ $section }}" class="group/nav mt-1" @if ($isHere) data-here @endif
                         @if ($isHere || in_array($section, ['Content', 'Students'], true)) open @endif>
                    <summary class="flex list-none items-center gap-2.5 rounded-lg px-2.5 py-2 font-medium hover:bg-white/10 hover:text-white [&::-webkit-details-marker]:hidden {{ $isHere ? 'text-white' : '' }}">
                        <x-admin.nav-icon :name="$section" />
                        <span class="flex-1">{{ $section }}</span>
                        @if ($waiting > 0)
                            <span class="size-2 rounded-full bg-rose-400 group-open/nav:hidden"><span class="sr-only">{{ $waiting }} waiting</span></span>
                        @endif
                        <svg viewBox="0 0 20 20" fill="currentColor" class="size-4 opacity-60 transition-transform group-open/nav:rotate-90" aria-hidden="true">
                            <path fill-rule="evenodd" d="M8.22 5.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06-1.06L11.94 10 8.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/>
                        </svg>
                    </summary>
                    <div class="mb-2 ml-5 space-y-0.5 border-l border-white/15 pl-2.5">
                        @foreach ($links as $link)
                            <a href="{{ route($link['route']) }}" data-nav-link @if ($link['current']) aria-current="page" @endif
                               class="flex items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 {{ $link['current'] ? 'bg-brand-600 font-medium text-white' : 'hover:bg-white/10 hover:text-white' }}">
                                {{ $link['label'] }}
                                @if ($link['count'] > 0)
                                    <span class="rounded-full bg-rose-500 px-1.5 py-0.5 text-[11px] font-semibold text-white">{{ $link['count'] }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </details>
            @endforeach

            <p id="nav-empty" hidden class="px-2.5 py-3 text-brand-200/80">No screen by that name.</p>
        </nav>

        <div class="flex items-center justify-between gap-2 border-t border-white/10 px-5 py-3 text-sm">
            <p class="min-w-0 truncate text-white">{{ auth()->user()?->name }}</p>
            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button type="submit" class="shrink-0 rounded-lg px-2 py-1 hover:bg-white/10 hover:text-white">Sign out</button>
            </form>
        </div>
        <script>
            // Before the page paints, so the menu never jumps.
            (function () {
                let saved = {};
                try { saved = JSON.parse(localStorage.getItem('admin-nav') || '{}'); } catch (e) {}
                document.querySelectorAll('[data-nav-section]').forEach(function (d) {
                    if (d.dataset.navSection in saved && !d.hasAttribute('data-here')) d.open = saved[d.dataset.navSection];
                });
            })();
        </script>
    </aside>

    {{-- Main --}}
    <main id="main" class="flex-1 min-w-0">
        {{-- Heading and actions stack on narrow screens; the buttons wrap as
             whole buttons and never break their own label across lines. --}}
        <header class="bg-white border-b border-slate-200 px-4 py-4 sm:px-6 flex flex-col gap-3 xl:flex-row xl:items-start xl:justify-between xl:gap-6">
            <div class="min-w-0">
                {{-- Below a listing: the way back up to it. --}}
                @if ($here && ! request()->routeIs($here['link']['route']))
                    <nav aria-label="Breadcrumb" class="mb-1 text-xs text-slate-500">
                        {{ $here['section'] }} <span aria-hidden="true">/</span>
                        <a href="{{ route($here['link']['route']) }}" class="font-medium text-brand-700 hover:underline">{{ $here['link']['label'] }}</a>
                    </nav>
                @endif
                <h1 class="text-xl font-semibold tracking-tight text-slate-900">@yield('heading', 'Admin')</h1>
                @hasSection('subheading')
                    <p class="mt-0.5 text-sm text-slate-500 max-w-3xl">@yield('subheading')</p>
                @endif
            </div>
            @hasSection('actions')
                <div class="flex flex-wrap items-center gap-2 xl:shrink-0 xl:justify-end *:whitespace-nowrap">@yield('actions')</div>
            @endif
        </header>

        <div class="admin-content p-4 sm:p-6 space-y-4">
            @if (session('status'))
                <div data-flash role="status" class="flex items-start justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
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
                <div role="alert" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-800">
                    <p class="font-medium">{{ $errors->has('delete') ? 'Not deleted' : 'Please fix the following:' }}</p>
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

{{-- Asked before anything that cannot be undone: see data-confirm below. --}}
<dialog id="confirm-dialog" aria-labelledby="confirm-message"
        class="m-auto w-[calc(100%-2rem)] max-w-md rounded-xl p-6 shadow-xl backdrop:bg-slate-900/50">
    <p id="confirm-message" class="text-base font-medium text-slate-900"></p>
    <form method="dialog" class="mt-6 flex justify-end gap-2">
        <button value="cancel" class="btn btn-secondary">Cancel</button>
        <button value="ok" id="confirm-ok" class="btn btn-danger">Continue</button>
    </form>
</dialog>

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

        // Folded and opened sections stay as they were left.
        const sections = [...nav.querySelectorAll('[data-nav-section]')];
        let searching = false;

        sections.forEach(function (section) {
            section.querySelector('summary').addEventListener('click', function () {
                if (searching) return;
                try {
                    const saved = JSON.parse(localStorage.getItem('admin-nav') || '{}');
                    saved[section.dataset.navSection] = !section.open;
                    localStorage.setItem('admin-nav', JSON.stringify(saved));
                } catch (e) { /* private browsing: nothing to remember */ }
            });
        });

        // "Find a screen": `/` jumps to it, Enter opens the first match.
        const search = document.getElementById('nav-search');
        const links = [...nav.querySelectorAll('[data-nav-link]')];
        const wasOpen = new Map();

        search.addEventListener('input', function () {
            const term = search.value.trim().toLowerCase();
            if (term && !searching) sections.forEach(function (s) { wasOpen.set(s, s.open); });

            links.forEach(function (link) {
                const section = link.closest('[data-nav-section]')?.dataset.navSection ?? '';
                link.hidden = term !== '' && !(link.textContent + ' ' + section).toLowerCase().includes(term);
            });
            sections.forEach(function (s) {
                s.hidden = term !== '' && !s.querySelector('[data-nav-link]:not([hidden])');
                if (term) s.open = true; else if (searching) s.open = wasOpen.get(s);
            });
            document.getElementById('nav-empty').hidden = links.some(function (l) { return !l.hidden; });
            searching = term !== '';
        });
        search.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && searching) links.find(function (l) { return !l.hidden; })?.click();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            if (e.target.closest('input, textarea, select, [contenteditable]')) return;
            e.preventDefault();
            if (getComputedStyle(opener.parentElement).display !== 'none') setOpen(true);
            search.focus();
        });

        /*
         * data-confirm on a form asks its question first, in a dialog that says
         * what the button will do (data-confirm-button).
         */
        const dialog = document.getElementById('confirm-dialog');
        let asking = null;

        document.addEventListener('submit', function (e) {
            const form = e.target;
            if (!form.dataset?.confirm || form.dataset.confirmed) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            asking = { form: form, submitter: e.submitter };
            document.getElementById('confirm-message').textContent = form.dataset.confirm;
            document.getElementById('confirm-ok').textContent = form.dataset.confirmButton || 'Continue';
            dialog.returnValue = '';
            dialog.showModal();
        }, true);
        dialog.addEventListener('close', function () {
            if (dialog.returnValue === 'ok' && asking) {
                asking.form.dataset.confirmed = '1';
                asking.form.requestSubmit(asking.submitter);
                delete asking.form.dataset.confirmed;
            }
            asking = null;
        });

        /*
         * data-guard on a form: leaving with unsaved changes asks first, and a
         * second click on Save while the first is on its way does nothing.
         */
        document.querySelectorAll('form[data-guard]').forEach(function (form) {
            let dirty = false;
            const mark = function () {
                dirty = true;
                const note = form.querySelector('[data-unsaved]');
                if (note) note.hidden = false;
            };

            form.addEventListener('input', mark);
            form.addEventListener('change', mark);
            form.addEventListener('submit', function (e) {
                if (e.defaultPrevented) return;
                if (form.dataset.sending) { e.preventDefault(); return; }
                form.dataset.sending = '1';
                dirty = false;
            });
            window.addEventListener('beforeunload', function (e) { if (dirty) e.preventDefault(); });
            // Back from the next page: the browser restores this one as it was.
            window.addEventListener('pageshow', function () { delete form.dataset.sending; });
        });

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
            toggle.className = 'sm:hidden flex w-full items-center justify-between card px-4 py-2.5 text-sm font-medium text-slate-700';
            toggle.innerHTML = '<span>Filters' + (active ? ' <span class="ml-1 rounded-full bg-brand-600 px-1.5 text-xs text-white">' + active + '</span>' : '') + '</span><span aria-hidden="true">▾</span>';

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
