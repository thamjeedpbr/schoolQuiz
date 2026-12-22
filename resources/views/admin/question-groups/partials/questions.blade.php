{{--
    The questions in this group, and how to add more.

    Deliberately not a field on the form above: the bank runs to thousands of
    rows, so the picker is a search that adds what is ticked one page at a time,
    and a save of the group must never silently rewrite its question list.
--}}
<div class="mt-8 max-w-3xl space-y-6">
    <section class="rounded border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-800">
                Questions in this group ({{ $attached->count() }})
            </h2>

            <div class="flex items-center gap-4">
            <a href="{{ route('admin.questions.create', ['group' => $record->id]) }}"
               class="rounded bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-700">
                New question for this group
            </a>

            @if ($attached->isNotEmpty())
                <button form="reorder-questions" type="submit"
                        class="text-sm text-slate-700 underline hover:text-slate-900">
                    Save order
                </button>
            @endif
            </div>
        </div>

        @if ($attached->isEmpty())
            <p class="px-5 py-8 text-center text-sm text-slate-500">
                Nothing here yet. Find questions below and add them.
            </p>
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($attached as $question)
                    <li class="flex items-start gap-3 px-5 py-3">
                        <input type="number" form="reorder-questions"
                               name="order[{{ $question->id }}]"
                               value="{{ $question->pivot->order }}"
                               min="0" max="999"
                               class="w-16 shrink-0 rounded border border-slate-300 px-2 py-1 text-sm">

                        <div class="min-w-0 flex-1">
                            <p class="text-sm text-slate-800">{{ Str::limit($question->body, 140) }}</p>
                            <p class="mt-0.5 text-xs text-slate-500">
                                #{{ $question->id }} ·
                                {{ $question->type->label() }} ·
                                {{ $question->grade_id ? 'Class ' . $question->grade->number : 'Any class' }} ·
                                {{ $question->subject?->translate('name') ?? '—' }} ·
                                {{ $question->status->value }}
                            </p>
                        </div>

                        {{-- Where students see it: only here, or here and in the general feed. --}}
                        <button form="general-{{ $question->id }}" type="submit"
                                title="{{ $question->is_general ? 'Click to show it only inside this group' : 'Click to also serve it in the general feed' }}"
                                class="shrink-0 rounded px-2 py-1 text-xs font-medium {{ $question->is_general ? 'bg-emerald-100 text-emerald-800 hover:bg-emerald-200' : 'bg-amber-100 text-amber-800 hover:bg-amber-200' }}">
                            {{ $question->is_general ? 'Group + feed' : 'This group only' }}
                        </button>

                        <button form="detach-{{ $question->id }}" type="submit"
                                class="shrink-0 text-sm text-rose-600 underline hover:text-rose-800">
                            Remove
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="rounded border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-800">Add questions from the bank</h2>
            <p class="mt-0.5 text-xs text-slate-500">
                Only {{ $record->medium->label() }} questions are shown — a group and its
                questions are written in the same medium. Questions already in this group
                are left out.
            </p>
        </div>

        <form method="GET" class="grid gap-3 border-b border-slate-100 px-5 py-4 sm:grid-cols-5">
            <x-admin.field name="search" label="Search text" :value="request('search')" />

            <x-admin.field name="subject_id_filter" label="Subject" type="select"
                           :options="$subjects" :value="request('subject_id_filter')"
                           placeholder="Any subject" />

            <x-admin.field name="grade_id_filter" label="Class" type="select"
                           :options="$grades" :value="request('grade_id_filter')"
                           placeholder="Any class" />

            <x-admin.field name="is_general" label="Served in" type="select"
                           :options="['0' => 'Groups only', '1' => 'Also the feed']"
                           :value="request('is_general')" placeholder="Anywhere" />

            <div class="flex items-end gap-2">
                <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">
                    Find
                </button>
                <a href="{{ route('admin.question-groups.edit', $record) }}"
                   class="text-sm text-slate-600 underline">Reset</a>
            </div>
        </form>

        @if ($candidates === null)
            <p class="px-5 py-8 text-center text-sm text-slate-500">
                Search above to find questions to add.
            </p>
        @elseif ($candidates->isEmpty())
            <p class="px-5 py-8 text-center text-sm text-slate-500">
                Nothing matched. Try a different search.
            </p>
        @else
            <form method="POST" action="{{ route('admin.question-groups.questions.attach', $record) }}">
                @csrf

                <ul class="divide-y divide-slate-100">
                    @foreach ($candidates as $question)
                        <li class="flex items-start gap-3 px-5 py-3">
                            <input type="checkbox" name="questions[]" value="{{ $question->id }}"
                                   class="mt-1 shrink-0 rounded border-slate-300">

                            <div class="min-w-0 flex-1">
                                <p class="text-sm text-slate-800">{{ Str::limit($question->body, 140) }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">
                                    #{{ $question->id }} ·
                                    {{ $question->type->label() }} ·
                                    {{ $question->grade_id ? 'Class ' . $question->grade->number : 'Any class' }} ·
                                    {{ $question->subject?->translate('name') ?? '—' }} ·
                                    {{ $question->status->value }}
                                    @unless ($question->is_general)
                                        <span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 font-medium text-amber-800">
                                            this group only
                                        </span>
                                    @endunless
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>

                @error('questions')<p class="px-5 pb-2 text-xs text-rose-600">{{ $message }}</p>@enderror

                <div class="flex items-center justify-between border-t border-slate-100 px-5 py-3">
                    <button type="submit"
                            class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                        Add ticked questions
                    </button>

                    <div>{{ $candidates->links() }}</div>
                </div>
            </form>
        @endif
    </section>
</div>

{{-- Kept outside every other form, for the same no-nested-forms reason. --}}
@if ($attached->isNotEmpty())
    <form id="reorder-questions" method="POST"
          action="{{ route('admin.question-groups.questions.reorder', $record) }}">
        @csrf
    </form>

    @foreach ($attached as $question)
        <form id="detach-{{ $question->id }}" method="POST"
              action="{{ route('admin.question-groups.questions.detach', $record) }}">
            @csrf @method('DELETE')
            <input type="hidden" name="question_id" value="{{ $question->id }}">
        </form>

        <form id="general-{{ $question->id }}" method="POST"
              action="{{ route('admin.question-groups.questions.general', [$record, $question]) }}">
            @csrf
        </form>
    @endforeach
@endif
