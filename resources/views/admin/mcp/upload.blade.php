<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Upload a picture</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen grid place-items-center bg-slate-50 p-4">
    <main class="w-full max-w-md bg-white border border-slate-200 rounded-lg shadow-sm p-6 space-y-4">
        <div>
            <h1 class="text-lg font-semibold text-slate-900">
                {{ match ($target) { 'group_photos' => 'Add photos', 'group_icon', 'subject_icon' => 'Set the icon', default => 'Set the picture' } }}
            </h1>
            <p class="text-sm text-slate-600">for <strong>{{ $label }}</strong></p>
        </div>

        @if ($done)
            <p class="rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                Uploaded. Go back to your assistant and tell it you're done. You can upload more below.
            </p>
        @endif

        @if ($error)
            <p class="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">{{ $error }}</p>
        @endif

        <form method="POST" action="{{ $action }}" enctype="multipart/form-data" class="space-y-3">
            <input type="file" name="files[]" accept="{{ $accept }}" @if ($multiple) multiple @endif required
                   class="block w-full text-sm">
            <p class="text-xs text-slate-500">
                {{ match ($target) { 'group_icon' => 'PNG or WebP with transparency, up to 1 MB.', 'banner_image' => 'JPEG, PNG or WebP. Up to 2 MB beside the words, 4 MB when the picture is the whole banner.', default => 'JPEG, PNG or WebP, up to 4 MB each.' } }}
                {{ $multiple ? 'A set holds at most 10 photos.' : '' }}
                This link works for a limited time.
            </p>
            <button type="submit" class="rounded bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700">Upload</button>
        </form>
    </main>
</body>
</html>
