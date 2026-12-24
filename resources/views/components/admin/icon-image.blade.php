{{--
    The one uploaded picture of a record with HasIconImage. Its Remove button
    submits <x-admin.icon-image-remove>, which goes outside the edit form: a form
    cannot be nested inside another.
--}}
@props(['record', 'label' => 'Uploaded image', 'help' => null])

<div>
    <label for="icon_image" class="block text-sm font-medium text-slate-700">{{ $label }}</label>
    <p class="mt-0.5 text-xs text-slate-500">
        Optional. Square PNG, WebP or JPEG, best on a transparent background, up to 4&nbsp;MB.
        It is resized automatically. {{ $help }}
    </p>

    @if ($record->exists && $record->iconUrl())
        <div class="mt-2 flex items-center gap-3">
            <img src="{{ $record->iconUrl() }}" alt=""
                 class="h-16 w-16 rounded border border-slate-200 bg-slate-50 object-contain">
            <button form="remove-icon" class="text-sm text-rose-600 underline">Remove</button>
        </div>
    @endif

    <input type="file" id="icon_image" name="icon_image" accept="image/png,image/jpeg,image/webp"
           class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-brand-600 file:px-3 file:py-2 file:text-sm file:text-white">

    @error('icon_image')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
</div>
