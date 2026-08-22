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

                <x-admin.field name="exam_category_id" label="Exam tag" type="select"
                               :options="$examCategories" :value="$question->exam_category_id"
                               help="Optional, e.g. an LSS past paper. Does not restrict who sees it." />

                <x-admin.field name="status" label="Status" type="select" required
                               :options="$statuses" :value="$question->status?->value"
                               help="Only Active is served to students." />

                <x-admin.field name="level_id" label="XP level" type="select"
                               :options="$levels" :value="$question->level_id"
                               placeholder="— Any level —"
                               help="Leave on “Any level” unless this is meant for one. A level pins the question to students on exactly that level — and levels climb on their own, so anything unanswered here stops being served the moment a child levels past it." />
            </div>

            <x-admin.field name="is_general" label="Also serve in the general feed" type="checkbox"
                           :value="$question->exists ? $question->is_general : true"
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
                $selectedGroup = old('question_group_id', $currentGroups[0] ?? null);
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

        {{-- Options: MCQ, true/false, image identification --}}
        <div data-for-type="mcq true_false image_identify"
             class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <div>
                <h2 class="font-medium text-slate-900">Answer options</h2>
                <p class="text-xs text-slate-500">
                    Tick every correct option — more than one is allowed. Two to six
                    options; leave the rest blank.
                </p>
            </div>

            @php $options = old('options', $question->options?->toArray() ?? []); @endphp

            <div class="space-y-2">
                @for ($i = 0; $i < 6; $i++)
                    @php $option = $options[$i] ?? null; @endphp
                    {{-- True/false is exactly two, so rows 3-6 are hidden for it. --}}
                    <div @if ($i >= 2) data-not-for-type="true_false" @endif
                         class="flex items-start gap-3">
                        <label class="flex items-center gap-2 pt-2 shrink-0">
                            <input type="hidden" name="options[{{ $i }}][is_correct]" value="0">
                            <input type="checkbox" name="options[{{ $i }}][is_correct]" value="1"
                                   @checked((bool) ($option['is_correct'] ?? false))
                                   class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-400">
                            <span class="text-xs text-slate-500">correct</span>
                        </label>
                        <input type="text" name="options[{{ $i }}][body]"
                               value="{{ $option['body'] ?? '' }}"
                               placeholder="Option {{ $i + 1 }}"
                               class="flex-1 rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
                        <input type="hidden" name="options[{{ $i }}][order]" value="{{ $i }}">
                    </div>
                @endfor
            </div>

            @error('options')
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Payload: match pairs and fill-in-the-blank answers --}}
        <div data-for-type="match fill_blank"
             class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <div>
                <h2 class="font-medium text-slate-900" data-for-type="match">Match pairs</h2>
                <h2 class="font-medium text-slate-900" data-for-type="fill_blank">Blanks</h2>
                <p class="text-xs text-slate-500" data-for-type="match">
                    Each pair is one row. At least two.
                </p>
                <p class="text-xs text-slate-500" data-for-type="fill_blank">
                    Write the blank in the question text as ______ (six underscores).
                </p>
            </div>

            @php $payload = old('payload', $question->payload ?? []); @endphp

            <div data-for-type="match">
                <div class="mt-1 space-y-2">
                    @for ($i = 0; $i < 5; $i++)
                        <div class="grid gap-2 sm:grid-cols-2">
                            <input type="text" name="payload[pairs][{{ $i }}][left]"
                                   value="{{ $payload['pairs'][$i]['left'] ?? '' }}"
                                   placeholder="Left {{ $i + 1 }}"
                                   class="rounded border border-slate-300 px-3 py-2 text-sm">
                            <input type="text" name="payload[pairs][{{ $i }}][right]"
                                   value="{{ $payload['pairs'][$i]['right'] ?? '' }}"
                                   placeholder="Right {{ $i + 1 }}"
                                   class="rounded border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    @endfor
                </div>
            </div>

            <div data-for-type="fill_blank">
                <p class="text-xs text-slate-500">
                    One row per blank. Separate alternative spellings with a comma — any of
                    them counts as correct.
                </p>
                <div class="mt-1 space-y-2">
                    @for ($i = 0; $i < 3; $i++)
                        @php
                            $accepted = $payload['blanks'][$i]['accepted'] ?? [];
                            $accepted = is_array($accepted) ? implode(', ', $accepted) : $accepted;
                        @endphp
                        <div class="flex gap-2">
                            <input type="number" name="payload[blanks][{{ $i }}][position]"
                                   value="{{ $payload['blanks'][$i]['position'] ?? $i + 1 }}"
                                   class="w-20 rounded border border-slate-300 px-3 py-2 text-sm" placeholder="#">
                            <input type="text" name="payload[blanks][{{ $i }}][accepted]"
                                   value="{{ $accepted }}"
                                   placeholder="Accepted answers, comma separated"
                                   class="flex-1 rounded border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    @endfor
                </div>
            </div>

            @error('payload')
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        <div class="flex items-center gap-3">
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                {{ $isEdit ? 'Save changes' : 'Create question' }}
            </button>
            <a href="{{ route('admin.questions.index') }}" class="text-sm text-slate-600 underline">Cancel</a>
        </div>
    </form>

    {{-- Outside the main form: HTML forbids nesting one form inside another. --}}
    @if ($isEdit && $question->imageUrl())
        <form id="remove-image" method="POST" action="{{ route('admin.questions.image.destroy', $question) }}">
            @csrf
            @method('DELETE')
        </form>
    @endif

    {{--
        Show only the answer fields the chosen type actually uses.

        A match question has no options and an MCQ has no blanks, so showing all
        of them at once meant every editor scrolled past two thirds of the form
        that did not apply - and, worse, invited somebody to fill in a section
        that would be silently thrown away on save.

        Progressive enhancement on purpose: with no JavaScript every section is
        visible, which is exactly how this screen behaved before. Nothing is
        disabled, only hidden - the empty inputs still post and are dropped
        server-side as they always were, so the type is decided by the `type`
        column and never by which fields happened to be on screen.
    --}}
    {{--
        The `hidden` attribute comes from the UA stylesheet, so any element also
        carrying a Tailwind display class - `flex` on the option rows, `grid` on
        the match pairs - would out-specify it and stay visible. This is what
        makes the attribute actually mean hidden here.
    --}}
    <style>[hidden] { display: none !important; }</style>

    <script>
        (function () {
            const type = document.getElementById('type');
            if (!type) return;

            const shown = document.querySelectorAll('[data-for-type]');
            const hidden = document.querySelectorAll('[data-not-for-type]');

            function apply() {
                const current = type.value;

                shown.forEach(function (el) {
                    const types = el.dataset.forType.split(' ');
                    el.hidden = !types.includes(current);
                });

                hidden.forEach(function (el) {
                    const types = el.dataset.notForType.split(' ');
                    el.hidden = types.includes(current);
                });
            }

            type.addEventListener('change', apply);
            apply();
        })();
    </script>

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
