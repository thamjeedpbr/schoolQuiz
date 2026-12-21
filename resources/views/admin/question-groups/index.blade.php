@extends('admin.layout')

@section('title', 'Question groups')
@section('heading', 'Question groups')
@section('subheading', 'A passage or a video, then the questions about it.')

@section('actions')
    <a href="{{ route('admin.question-groups.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add group
    </a>
@endsection

@section('content')
    <div class="rounded border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900">
        A group sits beside the feed, not in front of it. Its questions come from the
        ordinary bank and are answered the ordinary way — points, streaks and the
        leaderboards all behave exactly as they do anywhere else. Use a group for
        questions that only make sense after reading or watching something.
        <span class="block mt-1">
            A group only reaches a student while it is <strong>live</strong>: active, inside
            its dates, in their medium, and at or below their class.
        </span>
    </div>

    {{-- Flat `?subject_id=` etc. - the model's `$filterable` declares them. --}}
    <form method="GET" class="mt-4 flex flex-wrap items-end gap-3">
        <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjects"
                       :value="request('subject_id')" placeholder="Any subject" />
        <x-admin.field name="type" label="Type" type="select" :options="$types"
                       :value="request('type')" placeholder="Any type" />
        <x-admin.field name="medium" label="Medium" type="select" :options="$mediums"
                       :value="request('medium')" placeholder="Any medium" />
        <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
        @if (request()->hasAny(['subject_id', 'type', 'medium']))
            <a href="{{ route('admin.question-groups.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        @endif
    </form>

    <x-admin.table
        :records="$records"
        route-name="admin.question-groups"
        :columns="[
            'Name' => fn ($r) => $r->name,
            'Type' => fn ($r) => $r->type->label(),
            'Medium' => fn ($r) => $r->medium->label(),
            'Subject' => fn ($r) => $r->subject?->translate('name') ?? '—',
            'Class' => fn ($r) => $r->grade_id ? 'Class ' . $r->grade->number : 'Any class',
            'Questions' => fn ($r) => $r->questions_count,
            'Live' => fn ($r) => $r->isLive() ? 'Yes' : 'No',
            'Featured' => fn ($r) => $r->is_featured ? 'Home screen' : '—',
            'Order' => fn ($r) => $r->order,
        ]" />
@endsection
