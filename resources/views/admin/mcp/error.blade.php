<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Couldn't connect</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen grid place-items-center bg-slate-50 p-4">
    <main class="max-w-md bg-white border border-slate-200 rounded-lg shadow-sm p-6">
        <h1 class="text-lg font-semibold text-slate-900">Couldn't connect to the admin panel</h1>
        <p class="mt-2 text-sm text-slate-600">{{ $message }}</p>
    </main>
</body>
</html>
