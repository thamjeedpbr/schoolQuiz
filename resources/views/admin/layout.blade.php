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
    <link rel="icon" type="image/png" href="{{ asset('logo/logo-mark.png') }}">
    @vite(['resources/css/app.css'])
</head>
<body class="h-full bg-slate-100 text-slate-800">
<div class="min-h-full lg:flex">

    {{-- Sidebar --}}
    <aside class="lg:w-64 lg:shrink-0 bg-slate-900 text-slate-300">
        <div class="px-5 py-4 border-b border-slate-800">
            {{-- The mark, not the full lockup: "LEARNING" under it is unreadable
                 at sidebar size, and the wordmark file carries its own purple
                 background, which would sit on this dark panel as a coloured box. --}}
            <a href="{{ route('admin.dashboard') }}" class="block">
                <img src="{{ asset('logo/logo-mark.png') }}" alt="{{ config('app.name') }}"
                     class="h-7 w-auto">
            </a>
            <p class="text-xs text-slate-500 mt-1.5">Admin panel</p>
        </div>

        <nav class="p-3 space-y-6 text-sm">
            @foreach ($adminNav as $section => $links)
                <div>
                    <p class="px-2 pb-1 text-[11px] uppercase tracking-wide text-slate-500">{{ $section }}</p>
                    @foreach ($links as $link)
                        @php $active = request()->routeIs($link['active']); @endphp
                        <a href="{{ route($link['route']) }}"
                           class="block rounded px-2 py-1.5 {{ $active ? 'bg-slate-700 text-white' : 'hover:bg-slate-800 hover:text-white' }}">
                            {{ $link['label'] }}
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
        <header class="bg-white border-b border-slate-200 px-6 py-4 flex items-center justify-between gap-4">
            <div>
                <h1 class="text-lg font-semibold text-slate-900">@yield('heading', 'Admin')</h1>
                @hasSection('subheading')
                    <p class="text-sm text-slate-500">@yield('subheading')</p>
                @endif
            </div>
            <div>@yield('actions')</div>
        </header>

        <div class="p-6 space-y-4">
            @if (session('status'))
                <div class="rounded border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
                    {{ session('status') }}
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
</body>
</html>
