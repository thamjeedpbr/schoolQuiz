@extends('admin.layout')

@section('title', $record->exists ? 'Edit plan' : 'Add plan')
@section('heading', $record->exists ? 'Edit plan' : 'Add plan')

@section('content')
    <x-admin.form-shell :record="$record" route-name="admin.plans" :label="$label">
        <x-admin.field name="code" label="Code" :value="$record->code" required
                       hint="Short and stable — FAMILY, SCHOOL. Never shown to a parent. FREE is what an unpaid account gets." />

        <x-admin.field name="exam_category_id" label="Exam category" type="select"
                       :options="$examCategories" :value="$record->exam_category_id"
                       placeholder="— every category —"
                       help="Who this plan is sold to. A category's own plans replace the general ones on that category's plans page; a category with none is offered the general plans. Leave FREE on every category." />

        <x-admin.translatable name="name" label="Name" :value="$record->name ?? []" />
        <x-admin.translatable name="description" label="Description" :value="$record->description ?? []"
                              hint="The line under the price on the pricing card." />

        <x-admin.field name="trial_days" label="Trial days" type="number"
                       :value="$record->trial_days ?? 0"
                       hint="How long a new student's free trial lasts, when this is the plan new students in its category start on. A plan with prices stays for sale either way." />

        <x-admin.field name="includes_premium" label="Includes premium questions" type="checkbox"
                       :value="$record->includes_premium" />

        <div>
            <span class="block text-sm font-medium text-slate-700">Features included</span>
            <p class="text-xs text-slate-500">
                Anything left unticked shows a lock in the app and opens the plans page.
                A paid plan always includes the FREE plan's features as well.
                The Daily Quiz is always included: it is open to everyone, once a day.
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
                    {{-- Every plan has the Daily Quiz (Plan::allows): shown ticked, not a choice. --}}
                    @php $always = $feature === \App\Enums\Feature::DailyQuiz; @endphp
                    <label class="flex items-center gap-2 rounded border border-slate-200 px-3 py-2 text-sm">
                        <input type="checkbox" name="features[]" value="{{ $feature->value }}"
                               @checked($always || in_array($feature->value, $selected, true))
                               @if ($always) onclick="return false" aria-disabled="true" @endif
                               class="rounded border-slate-300 text-slate-800 focus:ring-slate-400">
                        {{ $feature->label() }}@if ($always) <span class="text-xs text-slate-500">(always)</span>@endif
                    </label>
                @endforeach
            </div>

            @error('features')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            @error('features.*')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <x-admin.field name="is_default" label="New students start here (free trial)" type="checkbox"
                       :value="$record->is_default"
                       help="One per exam category, plus one general trial for categories without their own — ticking it unticks the others in the same category. Every student gets this trial once in each category they are in." />

        <x-admin.field name="order" label="Order" type="number" :value="$record->order ?? 0" />
        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true" />
    </x-admin.form-shell>
@endsection
