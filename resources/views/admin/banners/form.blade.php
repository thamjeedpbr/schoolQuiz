@extends('admin.layout')

@section('title', $record->exists ? 'Edit banner' : 'New banner')
@section('heading', $record->exists ? 'Edit banner' : 'New banner')
@section('subheading', 'Either the app draws the card in the house colours from your words, or you supply one finished picture and it fills the whole banner.')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.banners" label="banner" files>
        <x-admin.field name="layout" label="Layout" type="select" required
                       :value="$record->layout?->value ?? App\Enums\BannerLayout::Card->value"
                       :options="$layouts"
                       help="House card: you type the words, the app paints the purple card and the button. Full image: one picture fills the banner and the words below are ignored — use it only for finished artwork." />

        <div class="rounded border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
            <strong>Before choosing Full image:</strong> whatever the picture says is baked into
            it. It cannot be translated, it cannot re-wrap on a small phone, and a screen reader
            can only read the heading you type below. For anything a child has to <em>read</em>,
            the house card is the better banner.
        </div>

        <x-admin.translatable name="tag" label="Tag" :value="$record->tag ?? []" />
        <p class="-mt-3 text-xs text-slate-500">
            The small pill above the heading, e.g. &ldquo;Daily challenge&rdquo;. Leave blank for none.
        </p>

        <x-admin.translatable name="title" label="Heading" :value="$record->title ?? []" />
        <p class="-mt-3 text-xs text-slate-500">
            Required either way. On a full-image banner it is not shown — it names the banner
            in this list and is the picture&rsquo;s alt text for a screen reader.
        </p>
        <x-admin.translatable name="subtitle" label="Sub heading" :value="$record->subtitle ?? []" />
        <x-admin.translatable name="cta_label" label="Button text" :value="$record->cta_label ?? []" />

        <x-admin.field name="link_url" label="Link" :value="$record->link_url"
                       placeholder="/app/play"
                       help="Somewhere in the app, starting with a slash (/app/leaderboards), or a full https:// address. Leave blank and the banner is not tappable — no button is shown either. For the Daily Quiz use /app/play?daily=1 — /app/play on its own is endless practice." />

        <div>
            <label for="image" class="block text-sm font-medium text-slate-700">Picture</label>
            <p class="mt-0.5 text-xs text-slate-500">
                <strong>House card:</strong> an optional cut-out for the right-hand side — a
                character or object on a transparent background works best, up to 2&nbsp;MB. Do
                not put the words in it; they have to stay translatable and readable at phone
                widths.
                <br>
                <strong>Full image:</strong> required, and it is the whole banner. Design it
                wide rather than tall — it is shown at the full width of a phone with nothing
                cropped — and up to 4&nbsp;MB. PNG, JPEG, WebP or SVG either way.
            </p>

            @if ($record->exists && $record->imageUrl())
                <div class="mt-2 flex items-center gap-3">
                    <img src="{{ $record->imageUrl() }}" alt=""
                         class="h-20 w-20 rounded border border-slate-200 bg-slate-50 object-contain">
                    <button form="remove-image" class="text-sm text-rose-600 underline">Remove</button>
                </div>
            @endif

            <input type="file" id="image" name="image" accept="image/*"
                   class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded file:border-0 file:bg-slate-900 file:px-3 file:py-2 file:text-sm file:text-white">

            @error('image')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-admin.field name="starts_at" label="Starts" type="datetime-local"
                           :value="$record->starts_at?->format('Y-m-d\TH:i')"
                           help="Blank means it is on as soon as it is active." />
            <x-admin.field name="ends_at" label="Ends" type="datetime-local"
                           :value="$record->ends_at?->format('Y-m-d\TH:i')"
                           help="Blank means it runs until switched off." />
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <x-admin.field name="order" label="Order" type="number" required
                           :value="$record->order ?? 0"
                           help="Lowest first. Banners share the same slot and rotate." />

            <x-admin.field name="is_active" label="Active" type="checkbox"
                           :value="$record->exists ? $record->is_active : true" />
        </div>
    </x-admin.form-shell>

    {{-- Outside the main form: HTML forbids nesting one form inside another. --}}
    @if ($record->exists && $record->imageUrl())
        <form id="remove-image" method="POST" action="{{ route('admin.banners.image.destroy', $record) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif
@endsection
