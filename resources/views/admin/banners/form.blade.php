@extends('admin.layout')

@section('title', $record->exists ? 'Edit banner' : 'New banner')
@section('heading', $record->exists ? 'Edit banner' : 'New banner')
@section('subheading', 'Either the app draws the card in the house colours from your words, or you supply one finished picture and it fills the whole banner.')

@section('content')
    @php
        [$linkTo, $groupId] = App\Support\BannerLink::read($record->link_url);
        $linkTo = old('link_to', $linkTo);
    @endphp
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

        <x-admin.translatable name="title" required label="Heading" :value="$record->title ?? []" />
        <p class="-mt-3 text-xs text-slate-500">
            Required either way. On a full-image banner it is not shown — it names the banner
            in this list and is the picture&rsquo;s alt text for a screen reader.
        </p>
        <x-admin.translatable name="subtitle" label="Sub heading" :value="$record->subtitle ?? []" />
        <x-admin.translatable name="cta_label" label="Button text" :value="$record->cta_label ?? []" />

        <fieldset class="space-y-3">
            <div>
                <label for="link_to" class="block text-sm font-medium text-slate-700">When tapped, open</label>
                <select id="link_to" name="link_to"
                        class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-brand-200">
                    <option value="">Nothing — the banner cannot be tapped</option>
                    @foreach (App\Support\BannerLink::grouped() as $heading => $options)
                        <optgroup label="{{ $heading }}">
                            @foreach ($options as $value => $label)
                                <option value="{{ $value }}" @selected($linkTo === $value)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                    <optgroup label="Somewhere else">
                        <option value="{{ App\Support\BannerLink::CUSTOM }}" @selected($linkTo === App\Support\BannerLink::CUSTOM)>Another address…</option>
                    </optgroup>
                </select>
                @error('link_to')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                <p class="mt-1 text-xs text-slate-500">With nothing to open, the button is not shown either.</p>
            </div>

            <div data-link-to="{{ App\Enums\PushDestination::QuestionGroup->value }}">
                <x-admin.field name="question_group_id" type="select" label="Question group"
                               :options="App\Support\QuestionGroupOptions::list($groupId)" :value="$groupId"
                               placeholder="Choose a group"
                               help="Every child in this exam category sees the banner, but only those in the group's medium, and its class or above, can open the group." />
            </div>

            <div data-link-to="{{ App\Support\BannerLink::CUSTOM }}">
                <x-admin.field name="link_url" label="Address"
                               :value="$linkTo === App\Support\BannerLink::CUSTOM ? $record->link_url : null"
                               help="A full https:// address, or a page in the app starting with a slash (/app/play?subject_id=3)." />
            </div>
        </fieldset>

        <x-admin.field name="tap_animation" type="select" label="Animation when tapped"
                       :options="$animations" :value="$record->tap_animation?->value"
                       placeholder="No animation"
                       help="Plays over the screen for about three seconds while the page above opens. App versions from before this was added just open the page." />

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
                cropped — and up to 4&nbsp;MB.
                <br>
                JPEG, PNG or WebP. For a picture that moves, upload an animated WebP or an
                animated PNG; it keeps playing in the app and on the website.
            </p>

            @if ($record->exists && $record->imageUrl())
                <div class="mt-2 flex items-center gap-3">
                    <img src="{{ $record->imageUrl() }}" alt=""
                         class="h-20 w-20 rounded border border-slate-200 bg-slate-50 object-contain">
                    <button form="remove-image" class="text-sm text-rose-600 underline">Remove</button>
                </div>
            @endif

            <input type="file" id="image" name="image" accept="image/*"
                   class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-brand-600 file:px-3 file:py-2 file:text-sm file:text-white">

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

    <script>
        // Shows only the field the chosen link needs. Without it, both show.
        (() => {
            const choice = document.getElementById('link_to');
            const refresh = () => document.querySelectorAll('[data-link-to]').forEach((el) => {
                el.hidden = el.dataset.linkTo !== choice.value;
            });

            choice.addEventListener('change', refresh);
            refresh();
        })();
    </script>
@endsection
