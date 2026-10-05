@extends('admin.layout')

@section('title', 'Bulk add questions')
@section('heading', 'Bulk add questions')
@section('subheading', 'Choose where they belong once, then write the questions one after another.')

@section('actions')
    @if ($addedCount > 0)
        <a href="{{ route('admin.questions.bulk', ['new' => 1]) }}"
           class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
            Start a new batch
        </a>
    @endif
    <a href="{{ route('admin.questions.index') }}"
       class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
        Done — back to the bank
    </a>
@endsection

@section('content')
    @php
        // Open while there is nothing in the batch yet, or when one of these
        // fields is what failed - otherwise it folds to a one-line summary so
        // the question being written is what fills the screen.
        $sharedErrors = collect(['medium', 'grade_id', 'subject_id', 'topic_id', 'difficulty',
            'exam_category_id', 'status', 'level_id', 'question_group_id', 'year', 'source'])
            ->contains(fn (string $f): bool => $errors->has($f));
        $sharedOpen = $addedCount === 0 || $sharedErrors;

        $medium = old('medium', $shared['medium'] ?? '') ?: 'any';
        $currentType = old('type', $shared['type'] ?? 'mcq');
    @endphp

    <form method="POST" action="{{ route('admin.questions.bulk.store') }}"
          enctype="multipart/form-data" id="bulk-form"
          class="max-w-4xl space-y-5">
        @csrf

        {{-- Chosen once, carried to every question in the batch --}}
        <details id="shared" @if ($sharedOpen) open @endif
                 class="group bg-white border border-slate-200 rounded shadow-sm">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 p-5">
                <div class="min-w-0">
                    <h2 class="font-medium text-slate-900">Where these questions belong</h2>
                    <p id="shared-summary" class="mt-0.5 truncate text-xs text-slate-500"></p>
                </div>
                <span class="shrink-0 text-xs font-medium text-slate-600 underline group-open:hidden">Change</span>
                <span class="hidden shrink-0 text-xs font-medium text-slate-600 underline group-open:inline">Hide</span>
            </summary>

            <div class="space-y-4 border-t border-slate-100 p-5">
                <p class="text-xs text-slate-500">
                    Every question you add is saved with these. They stay as they are from
                    one question to the next — change any of them whenever you need to.
                </p>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.field name="medium" label="Medium" type="select"
                                   :options="$mediums" :value="$shared['medium'] ?? null"
                                   placeholder="— Any medium —" />

                    <x-admin.field name="grade_id" label="Class" type="select"
                                   :options="['' => 'Any class — served to everyone'] + $grades"
                                   :value="$shared['grade_id'] ?? null" />

                    <x-admin.field name="subject_id" label="Subject" type="select" required
                                   :options="$subjects" :value="$shared['subject_id'] ?? null" />

                    <x-admin.field name="topic_id" label="Topic" type="select"
                                   :options="$topics" :value="$shared['topic_id'] ?? null" />

                    <x-admin.field name="difficulty" label="Difficulty" type="select" required
                                   :options="$difficulties" :value="$shared['difficulty'] ?? null" />

                    <x-admin.field name="status" label="Status" type="select" required
                                   :options="$statuses" :value="$shared['status'] ?? null"
                                   help="Only Active is served to students." />

                    <x-admin.field name="exam_category_id" label="Exam tag" type="select"
                                   :options="$examCategories" :value="$shared['exam_category_id'] ?? null" />

                    <x-admin.field name="level_id" label="XP level" type="select"
                                   :options="$levels" :value="$shared['level_id'] ?? null"
                                   placeholder="— Any level —" />

                    <div>
                        <input type="hidden" name="groups_shown" value="1">
                        <x-admin.field name="question_group_id" label="Question set" type="select"
                                       :options="$groupsByMedium[$medium] ?? []"
                                       :value="$shared['question_group_id'] ?? null"
                                       placeholder="— Not in a set —"
                                       help="Only sets in the chosen medium are listed." />
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <x-admin.field name="year" label="Past-paper year" type="number"
                                       :value="$shared['year'] ?? null" />
                        <x-admin.field name="source" label="Source" :value="$shared['source'] ?? null" />
                    </div>
                </div>

                <x-admin.field name="is_general" label="Also serve in the general feed" type="checkbox"
                               :value="$shared['is_general'] ?? true"
                               help="Untick only for questions that make no sense outside their set." />
            </div>
        </details>

        {{-- The question being written now --}}
        <div id="question-card" class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <div class="flex items-baseline justify-between gap-3">
                <h2 class="font-medium text-slate-900">Question {{ $addedCount + 1 }}</h2>
                @if ($addedCount > 0)
                    <span class="text-xs text-slate-500">{{ $addedCount }} added in this batch</span>
                @endif
            </div>

            <div>
                <span class="block text-sm font-medium text-slate-700">Question type</span>
                <div class="mt-1 flex flex-wrap gap-2">
                    @foreach ($types as $value => $label)
                        <label class="cursor-pointer">
                            <input type="radio" name="type" value="{{ $value }}" class="peer sr-only"
                                   @checked((string) $currentType === (string) $value)>
                            <span class="block rounded border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 peer-checked:border-slate-900 peer-checked:bg-slate-900 peer-checked:text-white peer-checked:hover:bg-slate-800 peer-focus-visible:ring-2 peer-focus-visible:ring-slate-400">
                                {{ $label }}
                            </span>
                        </label>
                    @endforeach
                </div>
                <p class="mt-1 text-xs text-slate-500">The next question starts on the type you used last.</p>
                @error('type')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </div>

            <x-admin.field name="body" label="Question text" type="textarea" required :rows="3" />
        </div>

        @include('admin.questions.partials.answers')

        <details class="bg-white border border-slate-200 rounded shadow-sm"
                 @if ($errors->hasAny(['explanation', 'image', 'points']) || old('explanation')) open @endif>
            <summary class="cursor-pointer list-none p-5 font-medium text-slate-900">
                Explanation, picture and points
                <span class="text-xs font-normal text-slate-500">— optional</span>
            </summary>

            <div class="space-y-4 border-t border-slate-100 p-5">
                <x-admin.field name="explanation" label="Explanation" type="textarea" :rows="3"
                               help="Shown only after the student has answered." />

                <div>
                    <label for="image" class="block text-sm font-medium text-slate-700">Picture</label>
                    <p class="text-xs text-slate-500">For image-identification questions. JPEG, PNG or WebP, up to 4&nbsp;MB.</p>
                    <input type="file" id="image" name="image" accept="image/*"
                           class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded file:border-0 file:bg-slate-800 file:px-3 file:py-1.5 file:text-sm file:text-white hover:file:bg-slate-700">
                    @error('image')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </div>

                <div class="sm:w-1/3">
                    <x-admin.field name="points" label="Points override" type="number"
                                   help="Leave blank to use the difficulty default." />
                </div>
            </div>
        </details>

        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                Save &amp; add next
            </button>
            <span class="text-xs text-slate-500">or press Ctrl + Enter</span>
        </div>
    </form>

    @if ($added->isNotEmpty())
        <div class="mt-8 max-w-4xl bg-white border border-slate-200 rounded shadow-sm">
            <h2 class="border-b border-slate-100 p-5 font-medium text-slate-900">
                Added in this batch ({{ $addedCount }})
            </h2>
            <ul class="divide-y divide-slate-100">
                @foreach ($added as $q)
                    <li class="flex items-center gap-3 px-5 py-3 text-sm">
                        <span class="w-14 shrink-0 text-xs text-slate-400">#{{ $q->id }}</span>
                        <span class="min-w-0 flex-1 truncate text-slate-800">{{ $q->body }}</span>
                        <span class="hidden shrink-0 text-xs text-slate-500 sm:inline">{{ $q->type->label() }}</span>
                        <a href="{{ route('admin.questions.edit', $q) }}"
                           class="shrink-0 text-xs text-slate-600 underline">Edit</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <script>
        (function () {
            const form = document.getElementById('bulk-form');

            // Ctrl/Cmd + Enter saves from anywhere in the form.
            form.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                    e.preventDefault();
                    form.requestSubmit();
                }
            });

            // Straight to the question text, so the next one can be typed at once.
            @unless ($sharedOpen && $addedCount === 0)
                const firstError = form.querySelector('.border-rose-400');
                (firstError || document.getElementById('body')).focus();
            @endunless

            // The set list follows the medium, as the server will only accept
            // a set in the question's own medium.
            const groups = @json($groupsByMedium);
            const medium = document.getElementById('medium');
            const group = document.getElementById('question_group_id');

            medium.addEventListener('change', function () {
                const keep = group.value;
                const sets = groups[medium.value || 'any'] || {};
                group.length = 1;
                Object.entries(sets).forEach(function ([id, label]) {
                    group.add(new Option(label, id, false, id === keep));
                });
            });

            // The folded panel says what is chosen, so nobody has to open it to check.
            const summary = document.getElementById('shared-summary');
            const summarised = ['medium', 'grade_id', 'subject_id', 'difficulty', 'status', 'question_group_id'];

            function summarise() {
                summary.textContent = summarised.map(function (id) {
                    const el = document.getElementById(id);
                    if (!el || (id === 'question_group_id' && !el.value)) return null;
                    const text = el.options[el.selectedIndex]?.text.trim();
                    // "Malayalam" alone reads as the subject of the same name.
                    return id === 'medium' && el.value ? text + ' medium' : text;
                }).filter(Boolean).join(' · ');
            }

            document.getElementById('shared').addEventListener('change', summarise);
            summarise();
        })();
    </script>
@endsection
