@extends('admin.layout')

@section('title', $template ? 'Edit template' : 'New template')
@section('heading', $template ? 'Edit template' : 'New template')
@section('subheading', 'Children and their parents read this on a phone: short, warm and playful. The whole audience gets it, girls and boys, so write for both.')

@section('content')
    <form method="POST" class="max-w-3xl space-y-5"
          action="{{ $template ? route('admin.push.templates.update', $template) : route('admin.push.templates.store') }}">
        @csrf
        @if ($template) @method('PUT') @endif

        <div class="space-y-4 rounded border border-slate-200 bg-white p-5 shadow-sm">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="title_ml" label="Title (Malayalam)" :value="$template?->title['ml'] ?? ''" help="Up to {{ $titleMax }} characters. A phone shows about 40." />
                <x-admin.field name="title_en" label="Title (English)" :value="$template?->title['en'] ?? ''" />
                <x-admin.field name="body_ml" type="textarea" :rows="3" label="Message (Malayalam)" :value="$template?->body['ml'] ?? ''" help="Up to {{ $bodyMax }} characters. Shorter is better." />
                <x-admin.field name="body_en" type="textarea" :rows="3" label="Message (English)" :value="$template?->body['en'] ?? ''" />
                <x-admin.field name="moment" type="select" label="For" :options="$moments" :value="$template?->moment->value ?? 'play'" required />
                <div>
                    <label for="destination" class="block text-sm font-medium text-slate-700">When tapped, open</label>
                    <select id="destination" name="destination"
                            class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
                        @foreach ($destinations as $heading => $options)
                            <optgroup label="{{ $heading }}">
                                @foreach ($options as $value => $label)
                                    <option value="{{ $value }}" @selected(old('destination', $template?->destination->value ?? 'home') === $value)>{{ $label }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    @error('destination')
                        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>
            <x-admin.field name="is_active" type="checkbox" label="Offer it when writing a notification" :value="$template?->is_active ?? true" />
        </div>

        <div class="flex items-center gap-3">
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">Save template</button>
            <a href="{{ route('admin.push.index', ['tab' => 'templates']) }}" class="text-sm text-slate-600 underline">Back</a>
        </div>
    </form>
@endsection
