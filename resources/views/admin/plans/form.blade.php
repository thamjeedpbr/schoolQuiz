@extends('admin.layout')

@section('title', $record->exists ? 'Edit plan' : 'Add plan')
@section('heading', $record->exists ? 'Edit plan' : 'Add plan')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.plans" :label="$label">
        <x-admin.field name="code" label="Code" :value="$record->code" required
                       hint="Short and stable — FAMILY, SCHOOL. Never shown to a parent. FREE is what an unpaid account gets." />

        <x-admin.translatable name="name" label="Name" :value="$record->name ?? []" />
        <x-admin.translatable name="description" label="Description" :value="$record->description ?? []"
                              hint="The line under the price on the pricing card." />

        <x-admin.field name="included_students" label="Children included" type="number"
                       :value="$record->included_students ?? 2" required
                       hint="How many children one subscription covers. Extra slots on top are sold only when switched on under System → Settings." />

        <x-admin.field name="trial_days" label="Trial days" type="number"
                       :value="$record->trial_days ?? 0"
                       hint="How long a new account's free trial lasts, when this is the plan new accounts start on. A plan with prices stays for sale either way." />

        <x-admin.field name="includes_premium" label="Includes premium questions" type="checkbox"
                       :value="$record->includes_premium" />

        <div>
            <span class="block text-sm font-medium text-slate-700">Features included</span>
            <p class="text-xs text-slate-500">
                Anything left unticked shows a lock in the app and opens the plans page.
                A paid plan always includes the FREE plan's features as well.
            </p>

            {{-- A new plan starts with every box ticked: forgetting to tick them
                 would sell a plan that unlocks nothing. --}}
            @php
                $selected = old('features', $record->exists
                    ? ($record->features ?? array_map(fn ($f) => $f->value, \App\Enums\Feature::storable()))
                    : array_map(fn ($f) => $f->value, \App\Enums\Feature::storable()));
            @endphp

            <div class="mt-2 grid grid-cols-1 sm:grid-cols-3 gap-2">
                @foreach (\App\Enums\Feature::storable() as $feature)
                    <label class="flex items-center gap-2 rounded border border-slate-200 px-3 py-2 text-sm">
                        <input type="checkbox" name="features[]" value="{{ $feature->value }}"
                               @checked(in_array($feature->value, $selected, true))
                               class="rounded border-slate-300 text-slate-800 focus:ring-slate-400">
                        {{ $feature->label() }}
                    </label>
                @endforeach
            </div>

            @error('features')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            @error('features.*')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <x-admin.field name="is_default" label="New accounts start here" type="checkbox"
                       :value="$record->is_default"
                       hint="Exactly one plan can hold this — ticking it unticks the others." />

        <x-admin.field name="order" label="Order" type="number" :value="$record->order ?? 0" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
