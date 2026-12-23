@extends('admin.layout')

@php $isEdit = $question->exists; @endphp

@section('title', $isEdit ? 'Edit question' : 'New question')
@section('heading', $isEdit ? 'Edit question' : 'New question')
@section('subheading', 'The answer fields follow the question type you pick.')

@section('content')
    <form method="POST"
          action="{{ $isEdit ? route('admin.questions.update', $question) : route('admin.questions.store') }}"
          enctype="multipart/form-data"
          class="max-w-4xl space-y-5">
        @csrf
        @if ($isEdit) @method('PUT') @endif

        @if (! $isEdit && ($forGroup ?? null))
            <input type="hidden" name="return_to_group" value="{{ $forGroup->id }}">
            <div class="rounded border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                Writing a question for <strong>{{ $forGroup->name }}</strong>. It is filed in that set and
                kept out of the general feed, so it is only ever asked inside the set. Medium, class and
                subject are copied from the set. Saving brings you back to it.
            </div>
        @endif

        @if ($isEdit && ($forGroup ?? null))
            <input type="hidden" name="return_to_group" value="{{ $forGroup->id }}">
            <p class="text-sm text-slate-600">
                <a href="{{ route('admin.question-groups.edit', $forGroup) }}#group-questions" class="underline">← Back to {{ $forGroup->name }}</a>.
                Saving takes you back there too.
            </p>
        @endif

        {{-- Tagging: what decides who is served this question --}}
        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Where it belongs</h2>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="medium" label="Medium" type="select"
                               :options="$mediums" :value="$question->medium?->value"
                               placeholder="— Any medium —"
                               help="A student is only ever served questions in their own medium. Choose “Any medium” for a question with no language in it — “7 × 8 = ?” with numeric options reads the same to both, and one row then serves everybody instead of two that must be kept in step." />

                <x-admin.field name="grade_id" label="Class" type="select"
                               :options="['' => 'Any class — served to everyone'] + $grades"
                               :value="$question->grade_id"
                               help="Served to this class and every class above it. Leave as “Any class” for general knowledge or reasoning, which suits every child." />

                <x-admin.field name="subject_id" label="Subject" type="select" required
                               :options="$subjects" :value="$question->subject_id" />

                <x-admin.field name="topic_id" label="Topic" type="select"
                               :options="$topics" :value="$question->topic_id"
                               help="Optional. Drives weak-topic reporting." />

                <x-admin.field name="type" label="Question type" type="select" required
                               :options="$types" :value="$question->type?->value" />

                <x-admin.field name="difficulty" label="Difficulty" type="select" required
                               :options="$difficulties" :value="$question->difficulty?->value" />

                <x-admin.exam-category :category="$formCategory" />

                <x-admin.field name="status" label="Status" type="select" required
                               :options="$statuses" :value="$question->status?->value"
                               help="Only Active is served to students." />

                <x-admin.field name="level_id" label="Level" type="select"
                               :options="$levels" :value="$question->level_id"
                               placeholder="— Any level —"
                               help="Leave on “Any level” unless this is meant for one. A level pins the question to students on exactly that level — and levels climb on their own, so anything unanswered here stops being served the moment a child levels past it." />
            </div>

            <x-admin.field name="is_general" label="Also serve in the general feed" type="checkbox"
                           :value="$question->is_general ?? true"
                           help="Leave ticked for an ordinary question. Untick only when it makes no sense on its own — “what did the passage say?” needs its set, so it is kept out of the feed entirely." />

            @php
                // Only sets in this question's own medium: a set and its questions
                // are written in one language, and the server will not serve a
                // mismatch. A question set to "Any medium" has no language to
                // clash with, so it may join a set in either - hence the `any`
                // bucket, which holds all of them.
                $questionMedium = old('medium', $question->medium?->value) ?: 'any';
                $availableGroups = $groupsByMedium[$questionMedium] ?? [];
                $mediumLabel = $questionMedium === 'any'
                    ? 'any medium'
                    : \App\Enums\Medium::from($questionMedium)->label();
                $currentGroups = $question->exists ? $question->groups->pluck('id')->all() : [];
                $selectedGroup = old('question_group_id', $currentGroups[0] ?? ($forGroup ?? null)?->id);
            @endphp

            <div>
                {{-- A marker, because a select with "— None —" chosen posts an
                     empty string that is indistinguishable from a field the form
                     never offered. Without it, clearing the set would be ignored. --}}
                <input type="hidden" name="groups_shown" value="1">

                <x-admin.field name="question_group_id" label="Question set" type="select"
                               :options="$availableGroups" :value="$selectedGroup"
                               placeholder="— Not in a set —" />

                <p class="mt-1 text-xs text-slate-500">
                    @if ($questionMedium === 'any')
                        Every set — a question in “Any medium” fits one in either language.
                    @else
                        Sets in {{ $mediumLabel }}, this question's medium — change the medium
                        and save to see the others.
                    @endif
                    <a href="{{ route('admin.question-groups.index') }}" class="underline">Manage sets</a>.
                    @if ($availableGroups === [])
                        <span class="block">There are no sets to choose from yet.</span>
                    @endif
                </p>

                @if (count($currentGroups) > 1)
                    {{-- Only reachable from the group screen, which can attach the
                         same question to several sets. Saying so beats a dropdown
                         that silently drops the rest. --}}
                    <p class="mt-1 text-xs text-amber-700">
                        This question is currently in {{ count($currentGroups) }} sets. Saving
                        this form will leave it in only the one chosen above.
                    </p>
                @endif

                @error('question_group_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </div>
        </div>

        {{-- The question itself --}}
        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">The question</h2>

            <x-admin.field name="body" label="Question text" type="textarea" required
                           :value="$question->body" :rows="3" />

            <x-admin.field name="explanation" label="Explanation" type="textarea"
                           :value="$question->explanation" :rows="3"
                           help="Shown only after the student has answered." />

            <x-admin.field name="show_explanation" label="Show the explanation after answering" type="checkbox"
                           :value="$question->exists ? $question->show_explanation : true"
                           help="Untick to keep this question's explanation from students. Explanations are only shown at all while they are switched on under Settings{{ \App\Support\AppSettings::showAnswerExplanations() ? '' : ' — currently off for everyone' }}." />

            <div>
                <label for="image" class="block text-sm font-medium text-slate-700">Picture</label>
                <p class="text-xs text-slate-500">
                    For image-identification questions. JPEG, PNG or WebP, up to 4&nbsp;MB.
                    Uploading again replaces the current one.
                </p>

                @if ($isEdit && $question->imageUrl())
                    <div class="mt-2 flex items-start gap-3">
                        <img src="{{ $question->imageUrl() }}" alt=""
                             class="h-24 w-24 rounded border border-slate-200 object-cover">
                        <button form="remove-image" class="text-sm text-rose-600 underline">Remove</button>
                    </div>
                @endif

                <input type="file" id="image" name="image" accept="image/*"
                       class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded file:border-0 file:bg-slate-800 file:px-3 file:py-1.5 file:text-sm file:text-white hover:file:bg-slate-700">

                @error('image')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <x-admin.field name="points" label="Points override" type="number"
                               :value="$question->points"
                               help="Leave blank to use the difficulty default." />
                <x-admin.field name="year" label="Past-paper year" type="number" :value="$question->year" />
                <x-admin.field name="source" label="Source" :value="$question->source" />
            </div>
        </div>

        @include('admin.questions.partials.answers')

        <div class="flex items-center gap-3">
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                {{ $isEdit ? 'Save changes' : 'Create question' }}
            </button>
            <a href="{{ ($forGroup ?? null) ? route('admin.question-groups.edit', $forGroup).'#group-questions' : route('admin.questions.index') }}"
               class="text-sm text-slate-600 underline">Cancel</a>
        </div>
    </form>

    {{-- Outside the main form: HTML forbids nesting one form inside another. --}}
    @if ($isEdit && $question->imageUrl())
        <form id="remove-image" method="POST" action="{{ route('admin.questions.image.destroy', $question) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif


    {{-- Translation linking, once the question exists --}}
    @if ($isEdit)
        <div class="max-w-4xl bg-white border border-slate-200 rounded shadow-sm p-5 space-y-3">
            <h2 class="font-medium text-slate-900">Translation</h2>
            <p class="text-xs text-slate-500">
                Link this to the same question in the other medium. A student who answers
                one is then never served the other.
            </p>

            @if ($twins->isNotEmpty())
                <ul class="text-sm space-y-1">
                    @foreach ($twins as $twin)
                        <li class="flex items-center gap-2">
                            <span class="uppercase text-xs text-slate-500">{{ $twin->medium->value }}</span>
                            <a href="{{ route('admin.questions.edit', $twin) }}" class="text-slate-800 hover:underline">
                                {{ \Illuminate\Support\Str::limit($twin->body, 70) }}
                            </a>
                        </li>
                    @endforeach
                </ul>
                <form method="POST" action="{{ route('admin.questions.unlink-translation', $question) }}">
                    @csrf
                    <button class="text-sm text-rose-600 underline">Remove link</button>
                </form>
            @else
                <form method="POST" action="{{ route('admin.questions.link-translation', $question) }}"
                      class="flex items-end gap-2">
                    @csrf
                    <div class="flex-1">
                        <label for="question_id" class="block text-sm font-medium text-slate-700">
                            Other-medium question ID
                        </label>
                        <input type="number" name="question_id" id="question_id"
                               class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm">
                        @error('question_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Link</button>
                </form>
            @endif
        </div>
    @endif
@endsection
