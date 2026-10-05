<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in &middot; {{ config('app.name') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('logo/logo-mark.png') }}">
    @fonts
    @vite(['resources/css/app.css'])
</head>
<body class="h-full bg-slate-100">
<div class="min-h-full flex items-center justify-center p-6">
    <div class="w-full max-w-sm">
        <div class="text-center mb-6">
            {{-- The full lockup here, where there is room for it and a light
                 background to sit on. The name is in the alt text rather than
                 repeated beside the image, which a screen reader would read twice. --}}
            <img src="{{ asset('logo/logo.png') }}" alt="{{ config('app.name') }}"
                 class="mx-auto h-16 w-auto">
            <p class="mt-3 text-sm text-slate-500">Admin panel</p>
        </div>

        <form method="POST" action="{{ route('admin.login.attempt') }}"
              class="bg-white border border-slate-200 rounded shadow-sm p-6 space-y-4">
            @csrf

            @if ($errors->any())
                <div class="rounded border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800">
                    {{ $errors->first() }}
                </div>
            @endif

            <x-admin.field name="email" label="Email or phone" required />
            <x-admin.field name="password" label="Password" type="password" required />
            <x-admin.field name="remember" label="Keep me signed in" type="checkbox" />

            <button type="submit"
                    class="w-full rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                Sign in
            </button>
        </form>
    </div>
</div>
</body>
</html>
