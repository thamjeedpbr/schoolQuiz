@extends('admin.layout')

@section('title', 'Questions')
@section('heading', 'Question bank')
@section('subheading', 'A question is written in one medium. Malayalam and English versions are separate records.')

@section('actions')
    {{-- The three ways into the bank sit together: by hand, by spreadsheet, by
         AI. They used to be split between this bar and the sidebar, which read
         as though the panel had more than one question bank. --}}
    <a href="{{ route('admin.ai.generate') }}"
       class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
        Generate with AI
    </a>
    <a href="{{ route('admin.questions.import.form') }}"
       class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
        Import from Excel
    </a>
    <a href="{{ route('admin.questions.bulk') }}"
       class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
        Bulk add
    </a>
    <a href="{{ route('admin.questions.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add question
    </a>
@endsection

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.field name="search" label="Search text" :value="request('search')" />
        <x-admin.field name="medium" label="Medium" type="select" :options="$mediums + ['none' => 'No language (both)']" :value="request('medium')" placeholder="Any medium" />
        <x-admin.field name="status" label="Status" type="select" :options="['current' => 'All but archived'] + $statuses" :value="request('status')" placeholder="Any status" />
        {{-- "none" finds the class-less ones, which is otherwise impossible: an
             empty filter means "do not filter", not "has no class". --}}
        <x-admin.field name="grade_id" label="Class" type="select"
                       :options="['none' => 'No class (everyone)'] + $grades"
                       :value="request('grade_id')" placeholder="Any class" />
        <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjects" :value="request('subject_id')" placeholder="Any subject" />
        <x-admin.field name="type" label="Type" type="select" :options="$types" :value="request('type')" placeholder="Any type" />
        <x-admin.field name="difficulty" label="Difficulty" type="select" :options="$difficulties" :value="request('difficulty')" placeholder="Any difficulty" />
        <x-admin.field name="level_id" label="XP level" type="select" :options="['none' => 'No level (every level)'] + $levels" :value="request('level_id')" placeholder="Any level" />
        <x-admin.field name="verified" label="Verified" type="select" :options="$verifiedOptions" :value="request('verified')" placeholder="Verified or not" />
        <x-admin.field name="explanation" label="Explanation" type="select" :options="$explanationOptions" :value="request('explanation')" placeholder="Any" />

        {{-- Part of the filter form, so changing it keeps every other filter -
             a separate control would have had to re-post them all by hand. --}}
        <x-admin.field name="per_page" label="Rows" type="select" required
                       :options="$perPageOptions" :value="$perPage" />

        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.questions.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    @unless ($explanationsOn)
        <div class="rounded border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
            Explanations are switched <strong>off</strong> for every student. They are kept here and
            can still be edited; each question's shown/hidden choice applies again once they are
            switched on.
            @can('manage-settings')
                Switch them on under <a href="{{ route('admin.settings.index') }}" class="underline">Settings</a>.
            @endcan
        </div>
    @endunless

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-slate-500">
            {{ number_format($questions->total()) }} questions
            @if ($questions->hasPages())
                · showing {{ number_format($questions->firstItem() ?? 0) }}–{{ number_format($questions->lastItem() ?? 0) }}
            @endif
        </p>

        {{-- Hidden until something is ticked: an always-visible bar of disabled
             buttons is noise on the 99% of visits that are just looking. --}}
        <div id="bulk-bar" hidden
             class="flex flex-wrap items-center gap-3 rounded border border-slate-300 bg-white px-3 py-2 shadow-sm">
            <span class="text-sm text-slate-600"><span id="bulk-count">0</span> selected</span>
            <button type="button" id="bulk-edit-open"
                    class="rounded bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-700">
                Edit selected…
            </button>
            <span class="h-5 w-px bg-slate-200" aria-hidden="true"></span>
            <button type="button" data-bulk="active"
                    class="rounded bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-500">
                Publish
            </button>
            <button type="button" data-bulk="inactive"
                    class="rounded bg-amber-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-amber-500">
                Unpublish
            </button>
            <span class="h-5 w-px bg-slate-200" aria-hidden="true"></span>
            <button type="button" data-bulk-verify="1"
                    class="rounded bg-sky-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-sky-600">
                ✓ Verify
            </button>
            <button type="button" data-bulk-verify="0"
                    class="rounded border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
                Unverify
            </button>
            {{-- Only the ticked rows that qualify are deleted - the server
                 re-checks each one and skips the rest. --}}
            @if (auth()->user()->hasRole(['admin', 'super_admin']))
                <span class="h-5 w-px bg-slate-200" aria-hidden="true"></span>
                {{-- The safe removal: answers and reports keep pointing at it. --}}
                <button type="button" id="bulk-archive"
                        class="rounded border border-slate-300 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
                    Archive
                </button>
                <button type="button" id="bulk-delete"
                        class="rounded bg-red-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-600">
                    Delete
                </button>
            @endif
            <button type="button" id="bulk-clear" class="text-sm text-slate-500 underline">Clear</button>
        </div>
    </div>

    <p id="bulk-note" hidden class="rounded bg-slate-100 px-3 py-2 text-sm text-slate-700"></p>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="w-10 px-4 py-2.5">
                        <input type="checkbox" id="select-all" class="rounded border-slate-300"
                               aria-label="Select every question on this page">
                    </th>
                    <th class="w-8 py-2.5"><span class="sr-only">Show details</span></th>
                    <th class="px-4 py-2.5 font-medium">Question</th>
                    <th class="px-4 py-2.5 font-medium">Class / Subject</th>
                    <th class="px-4 py-2.5 font-medium">Type / Level</th>
                    <th class="px-4 py-2.5 font-medium">Medium</th>
                    <th class="px-4 py-2.5 font-medium">Status</th>
                    <th class="px-4 py-2.5 font-medium text-right">Actions</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($questions as $question)
                    <tr class="hover:bg-slate-50" data-row="{{ $question->id }}">
                        <td class="px-4 py-2.5">
                            <input type="checkbox" class="rounded border-slate-300" data-pick="{{ $question->id }}"
                                   aria-label="Select question {{ $question->id }}">
                        </td>
                        <td class="py-2.5">
                            {{-- Options and the answer key load only when opened. --}}
                            <button type="button" data-expand="{{ $question->id }}"
                                    data-url="{{ route('admin.questions.details', $question) }}"
                                    aria-expanded="false" aria-controls="details-{{ $question->id }}"
                                    class="flex size-7 items-center justify-center rounded text-slate-500 hover:bg-slate-200 hover:text-slate-800"
                                    title="Show options and correct answer">
                                <svg data-chevron viewBox="0 0 20 20" fill="currentColor" class="size-4 transition-transform" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/>
                                </svg>
                                <span class="sr-only">Show details for question {{ $question->id }}</span>
                            </button>
                        </td>
                        <td class="px-4 py-2.5 min-w-56 max-w-md whitespace-normal">
                            <a href="{{ route('admin.questions.edit', $question) }}" class="text-slate-800 hover:underline">
                                {{ \Illuminate\Support\Str::limit($question->body, 80) }}
                            </a>
                            @if ($question->translation_group_id)
                                <span class="ml-1 text-xs text-slate-400">linked</span>
                            @endif
                            @if (filled($question->explanation))
                                {{-- The explanation and its own switch, so an editor can
                                     read it and hide or restore it from the list. --}}
                                <div class="mt-1 flex items-start gap-2 text-xs">
                                    <span class="{{ $question->show_explanation ? 'text-slate-500' : 'text-slate-400 line-through' }}"
                                          title="{{ $question->explanation }}">
                                        {{ \Illuminate\Support\Str::limit($question->explanation, 90) }}
                                    </span>
                                    <form method="POST" action="{{ route('admin.questions.explanation.toggle', $question) }}" class="shrink-0">
                                        @csrf
                                        <button type="submit"
                                                class="rounded px-1.5 py-0.5 font-medium {{ $question->show_explanation ? 'bg-emerald-50 text-emerald-800 hover:bg-emerald-100' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }}"
                                                title="{{ $question->show_explanation ? 'Click to hide this explanation from students' : 'Click to show this explanation again' }}">
                                            {{ $question->show_explanation ? 'Shown' : 'Hidden' }}
                                        </button>
                                    </form>
                                </div>
                            @endif
                            {{-- What decides who is served it, at a glance: only the
                                 flags that differ from the default are drawn. --}}
                            @php $inSets = $question->groups; @endphp
                            @if ($question->is_premium || ! $question->is_general || $inSets->isNotEmpty() || $question->year || $question->source)
                                <div class="mt-1 flex flex-wrap items-center gap-1 text-xs">
                                    @if ($question->is_premium)
                                        <span class="rounded bg-amber-100 px-1.5 py-0.5 font-medium text-amber-800">Premium</span>
                                    @endif
                                    @if (! $question->is_general)
                                        <span class="rounded bg-violet-100 px-1.5 py-0.5 font-medium text-violet-800"
                                              title="Not served in the feed on its own">Only in sets</span>
                                    @endif
                                    @foreach ($inSets->take(2) as $set)
                                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-700" title="In this set">{{ \Illuminate\Support\Str::limit($set->name, 30) }}</span>
                                    @endforeach
                                    @if ($inSets->count() > 2)
                                        <span class="text-slate-500">+{{ $inSets->count() - 2 }} more</span>
                                    @endif
                                    @if ($question->year || $question->source)
                                        <span class="text-slate-500">{{ collect([$question->source, $question->year])->filter()->implode(' · ') }}</span>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap text-slate-600">
                            {{-- A question with no class is served to every student,
                                 so the list says that rather than "Class " with a
                                 blank where a number should be. --}}
                            @if ($question->grade)
                                Class {{ $question->grade->number }}
                            @else
                                <span class="font-medium text-indigo-700">Any class</span>
                            @endif
                            @if ($question->examCategory)
                                <span class="ml-1 rounded bg-sky-50 px-1.5 py-0.5 text-xs font-medium text-sky-800">{{ $question->examCategory->code }}</span>
                            @endif
                            <br>
                            <span class="text-xs">{{ $question->subject?->translate('name') }}</span>
                            @if ($question->topic)
                                <br><span class="text-xs text-slate-500">{{ $question->topic->translate('name') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap text-slate-600">
                            {{ $question->type->label() }}
                            <div class="mt-1 flex items-center gap-1 text-xs">
                                @php
                                    $difficultyTone = match ($question->difficulty->value) {
                                        'easy' => 'bg-emerald-50 text-emerald-800',
                                        'medium' => 'bg-amber-50 text-amber-800',
                                        default => 'bg-rose-50 text-rose-800',
                                    };
                                @endphp
                                <span class="rounded px-1.5 py-0.5 font-medium {{ $difficultyTone }}">{{ $question->difficulty->label() }}</span>
                                {{-- A set level is an exact match, so it is worth seeing:
                                     the question disappears once a child levels past it. --}}
                                @if ($question->level)
                                    <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-medium text-indigo-800"
                                          title="Only served at this XP level">Level {{ $question->level->level_number }}</span>
                                @else
                                    <span class="text-slate-400">Any level</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-2.5 uppercase text-slate-600">
                            {{-- A question with no language in it is served to both. --}}
                            @if ($question->medium)
                                {{ $question->medium->value }}
                            @else
                                <span class="font-medium text-indigo-700 normal-case">Any</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5">
                            @php
                                $tone = match ($question->status->value) {
                                    'active' => 'bg-emerald-100 text-emerald-800',
                                    'draft' => 'bg-amber-100 text-amber-800',
                                    default => 'bg-slate-200 text-slate-700',
                                };
                            @endphp
                            <span data-status-chip class="rounded px-2 py-0.5 text-xs font-medium {{ $tone }}">
                                {{ $question->status->label() }}
                            </span>
                            @include('admin.questions.partials.verified')
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            {{-- Still a real form, so the screen works with JS off.
                                 The script below intercepts the submit and swaps the
                                 chip in place instead of reloading. --}}
                            {{-- The tick: verified or not. A real form too, toggled in
                                 place by the script below. --}}
                            @php $isVerified = $question->verified_at !== null; @endphp
                            <form method="POST" class="inline" data-verify-form
                                  action="{{ route('admin.questions.verify', $question) }}">
                                @csrf
                                <button data-verify-button aria-pressed="{{ $isVerified ? 'true' : 'false' }}"
                                        title="{{ $isVerified ? 'Remove verification' : 'Mark as verified' }}"
                                        @class([
                                            'mr-2 inline-flex size-7 items-center justify-center rounded-full border align-middle',
                                            'border-emerald-600 bg-emerald-600 text-white hover:bg-emerald-700' => $isVerified,
                                            'border-slate-300 bg-white text-slate-400 hover:border-emerald-500 hover:text-emerald-600' => ! $isVerified,
                                        ])>
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="size-4" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0L3.3 9.7a1 1 0 0 1 1.4-1.4l3.8 3.8 6.8-6.8a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/>
                                    </svg>
                                    <span class="sr-only">{{ $isVerified ? 'Remove verification' : 'Mark as verified' }}</span>
                                </button>
                            </form>
                            @php $isLive = $question->status->value === 'active'; @endphp
                            <form method="POST" class="inline" data-status-form
                                  data-id="{{ $question->id }}"
                                  data-next="{{ $isLive ? 'inactive' : 'active' }}"
                                  action="{{ $isLive
                                      ? route('admin.questions.deactivate', $question)
                                      : route('admin.questions.activate', $question) }}">
                                @csrf
                                <button data-status-button
                                        class="{{ $isLive ? 'text-amber-700 hover:text-amber-900' : 'text-emerald-700 hover:text-emerald-900' }} underline">
                                    {{ $isLive ? 'Unpublish' : 'Publish' }}
                                </button>
                            </form>
                            <a href="{{ route('admin.questions.edit', $question) }}"
                               class="ml-2 text-slate-700 hover:text-slate-900 underline">Edit</a>
                            {{-- Only for a question nobody has used: not published,
                                 not verified, never answered. Always in the page
                                 for admins, shown or hidden, so un-ticking a row
                                 can reveal it without a reload. --}}
                            @if (auth()->user()->hasRole(['admin', 'super_admin']))
                                <form method="POST" data-delete-form
                                      action="{{ route('admin.questions.force-destroy', $question) }}"
                                      class="ml-2 inline" @if (! $question->isPermanentlyDeletable()) hidden @endif
                                      onsubmit="return confirm('Delete this question permanently? This cannot be undone.')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="text-red-700 underline hover:text-red-900">Delete</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-10 text-center text-slate-500">No questions match those filters.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($questions->hasPages())
        <div class="mt-4">{{ $questions->links() }}</div>
    @endif

{{--
    Publishing without losing your place.

    Flipping one chip used to be a full page load, which threw away the filters,
    the page you were on and your scroll position - most of the cost of working
    through a batch by hand. So the row buttons and the bulk bar both POST to one
    JSON route and repaint the rows that changed.

    Progressive enhancement, not a rewrite: the row buttons are still real forms
    that work with this script removed. The panel carries no framework and this
    does not add one.
--}}
<script>
    (() => {
        const table = document.querySelector('table');
        if (!table) return;

        const url = @json(route('admin.questions.status'));
        const token = document.querySelector('meta[name="csrf-token"]')?.content
            ?? document.querySelector('input[name="_token"]')?.value;

        const bar = document.getElementById('bulk-bar');
        const count = document.getElementById('bulk-count');
        const note = document.getElementById('bulk-note');
        const selectAll = document.getElementById('select-all');

        const picks = () => [...table.querySelectorAll('[data-pick]:checked')];

        /* The chip, the button and the form's action all describe one status, so
           they are repainted together - a chip saying Active above a Publish
           button is how a page starts lying about what it will do. */
        const CHIP = {
            active: ['bg-emerald-100', 'text-emerald-800'],
            inactive: ['bg-slate-200', 'text-slate-700'],
        };

        function paint(id, status, label) {
            const row = table.querySelector(`[data-row="${id}"]`);
            if (!row) return;

            const chip = row.querySelector('[data-status-chip]');
            if (chip) {
                chip.classList.remove(...CHIP.active, ...CHIP.inactive, 'bg-amber-100', 'text-amber-800');
                chip.classList.add(...(CHIP[status] ?? CHIP.inactive));
                chip.textContent = label;
            }

            const form = row.querySelector('[data-status-form]');
            const button = row.querySelector('[data-status-button]');
            if (!form || !button) return;

            const live = status === 'active';

            // A published question is never deletable. Unpublishing does not
            // make it so on its own (it may be verified or answered), so only
            // ever hide here - a reload shows it again if it qualifies.
            const deleteForm = row.querySelector('[data-delete-form]');
            if (deleteForm && live) deleteForm.hidden = true;

            form.dataset.next = live ? 'inactive' : 'active';
            form.action = form.action.replace(/\/(activate|deactivate)$/, live ? '/deactivate' : '/activate');
            button.textContent = live ? 'Unpublish' : 'Publish';
            button.className = `${live ? 'text-amber-700 hover:text-amber-900' : 'text-emerald-700 hover:text-emerald-900'} underline`;
        }

        function say(message) {
            if (!note) return;
            note.textContent = message;
            note.hidden = message === '';
        }

        async function send(ids, status) {
            say('');

            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ ids, status }),
            });

            if (!response.ok) {
                // The endpoint answers 422 in JSON with a real message, so show
                // that rather than a generic "something went wrong".
                const problem = await response.json().catch(() => null);

                throw new Error(problem?.message ?? `Request failed (${response.status})`);
            }

            const result = await response.json();

            result.updated.forEach((id) => paint(id, result.status, result.label));

            if (result.refused > 0) {
                // Editors may write questions but not publish them. Saying so
                // beats a bar that appears to do nothing.
                say(`${result.refused} question(s) were not changed — publishing is an administrator action.`);
            }

            return result;
        }

        function refresh() {
            const n = picks().length;

            if (count) count.textContent = String(n);
            if (bar) bar.hidden = n === 0;

            if (selectAll) {
                const all = table.querySelectorAll('[data-pick]').length;
                selectAll.checked = n > 0 && n === all;
                selectAll.indeterminate = n > 0 && n < all;
            }
        }

        table.addEventListener('change', (event) => {
            if (event.target.matches('[data-pick]')) refresh();
        });

        selectAll?.addEventListener('change', () => {
            table.querySelectorAll('[data-pick]').forEach((box) => { box.checked = selectAll.checked; });
            refresh();
        });

        document.getElementById('bulk-clear')?.addEventListener('click', () => {
            table.querySelectorAll('[data-pick]').forEach((box) => { box.checked = false; });
            refresh();
            say('');
        });

        // One row's button.
        table.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-status-form]');
            if (!form) return;

            event.preventDefault();

            const button = form.querySelector('[data-status-button]');
            button.disabled = true;

            try {
                await send([Number(form.dataset.id)], form.dataset.next);
            } catch {
                // Whatever went wrong, the server is the one that knows the real
                // status - so hand the job back to the ordinary page load rather
                // than leaving a chip that might be wrong.
                form.submit();
                return;
            } finally {
                button.disabled = false;
            }
        });

        // The bulk bar.
        bar?.querySelectorAll('[data-bulk]').forEach((button) => {
            button.addEventListener('click', async () => {
                const ids = picks().map((box) => Number(box.dataset.pick));
                if (ids.length === 0) return;

                bar.querySelectorAll('button').forEach((b) => { b.disabled = true; });

                try {
                    await send(ids, button.dataset.bulk);
                    picks().forEach((box) => { box.checked = false; });
                    refresh();
                } catch (error) {
                    say(error.message || 'That did not go through. Reload the page and try again.');
                } finally {
                    bar.querySelectorAll('button').forEach((b) => { b.disabled = false; });
                }
            });
        });

        refresh();

        /* ---- Verify: the tick in each row, toggled in place. ---- */

        const TICK_ON = ['border-emerald-600', 'bg-emerald-600', 'text-white', 'hover:bg-emerald-700'];
        const TICK_OFF = ['border-slate-300', 'bg-white', 'text-slate-400', 'hover:border-emerald-500', 'hover:text-emerald-600'];

        table.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-verify-form]');
            if (!form) return;

            event.preventDefault();

            const button = form.querySelector('[data-verify-button]');
            button.disabled = true;

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                    credentials: 'same-origin',
                });

                if (!response.ok) throw new Error(`Request failed (${response.status})`);

                const result = await response.json();
                const row = form.closest('[data-row]');

                row.querySelector('[data-verified-line]')?.insertAdjacentHTML('afterend', result.html);
                row.querySelector('[data-verified-line]')?.remove();
                const deleteForm = row.querySelector('[data-delete-form]');
                if (deleteForm) deleteForm.hidden = !result.deletable;

                const label = result.verified ? 'Remove verification' : 'Mark as verified';
                button.classList.remove(...TICK_ON, ...TICK_OFF);
                button.classList.add(...(result.verified ? TICK_ON : TICK_OFF));
                button.setAttribute('aria-pressed', String(result.verified));
                button.title = label;
                button.querySelector('.sr-only').textContent = label;
            } catch {
                // The server knows the truth; fall back to the plain form post.
                form.submit();
            } finally {
                button.disabled = false;
            }
        });

        /* ---- Bulk verify: the same repaint, for every ticked row. ---- */

        const bulkVerifyUrl = @json(route('admin.questions.verify.bulk'));

        bar?.querySelectorAll('[data-bulk-verify]').forEach((button) => {
            button.addEventListener('click', async () => {
                const ids = picks().map((box) => Number(box.dataset.pick));
                if (ids.length === 0) return;

                bar.querySelectorAll('button').forEach((b) => { b.disabled = true; });
                say('');

                try {
                    const response = await fetch(bulkVerifyUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                        credentials: 'same-origin',
                        body: JSON.stringify({ ids, verified: button.dataset.bulkVerify === '1' }),
                    });

                    if (!response.ok) {
                        const problem = await response.json().catch(() => null);
                        throw new Error(problem?.message ?? `Request failed (${response.status})`);
                    }

                    const result = await response.json();
                    const label = result.verified ? 'Remove verification' : 'Mark as verified';

                    result.rows.forEach(({ id, html, deletable }) => {
                        const row = table.querySelector(`[data-row="${id}"]`);
                        if (!row) return;

                        row.querySelector('[data-verified-line]')?.insertAdjacentHTML('afterend', html);
                        row.querySelector('[data-verified-line]')?.remove();
                        const deleteForm = row.querySelector('[data-delete-form]');
                        if (deleteForm) deleteForm.hidden = !deletable;

                        const tick = row.querySelector('[data-verify-button]');
                        if (tick) {
                            tick.classList.remove(...TICK_ON, ...TICK_OFF);
                            tick.classList.add(...(result.verified ? TICK_ON : TICK_OFF));
                            tick.setAttribute('aria-pressed', String(result.verified));
                            tick.title = label;
                            tick.querySelector('.sr-only').textContent = label;
                        }
                    });

                    if (result.refused > 0) say(`${result.refused} question(s) could not be changed.`);

                    picks().forEach((box) => { box.checked = false; });
                    refresh();
                } catch (error) {
                    say(error.message || 'That did not go through. Reload the page and try again.');
                } finally {
                    bar.querySelectorAll('button').forEach((b) => { b.disabled = false; });
                }
            });
        });

        /* ---- Bulk delete: permanent, for the ticked rows that qualify. ---- */

        const bulkDeleteUrl = @json(route('admin.questions.force-destroy.bulk'));

        document.getElementById('bulk-delete')?.addEventListener('click', async () => {
            const boxes = picks();
            const ids = boxes.map((box) => Number(box.dataset.pick));
            if (ids.length === 0) return;

            // A row whose Delete link is hidden is published, verified or used,
            // and the server will skip it - say so before asking.
            const eligible = boxes.filter((box) => {
                const form = box.closest('[data-row]')?.querySelector('[data-delete-form]');
                return form && !form.hidden;
            }).length;

            if (eligible === 0) {
                say('None of the selected questions can be deleted — only unpublished, unverified questions that were never answered or used in a daily quiz. Archive the others instead.');
                return;
            }

            const skipped = ids.length - eligible;
            const message = `Delete ${eligible} question(s) permanently? This cannot be undone.`
                + (skipped > 0 ? `\n\n${skipped} selected question(s) cannot be deleted and will be skipped.` : '');
            if (!confirm(message)) return;

            bar.querySelectorAll('button').forEach((b) => { b.disabled = true; });
            say('');

            try {
                const response = await fetch(bulkDeleteUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                    credentials: 'same-origin',
                    body: JSON.stringify({ ids }),
                });

                if (!response.ok) {
                    const problem = await response.json().catch(() => null);
                    throw new Error(problem?.message ?? `Request failed (${response.status})`);
                }

                const result = await response.json();

                result.deleted.forEach((id) => {
                    document.getElementById(`details-${id}`)?.remove();
                    table.querySelector(`[data-row="${id}"]`)?.remove();
                });

                const parts = [`${result.deleted.length} question(s) deleted.`];
                if (result.refused > 0) parts.push(`${result.refused} could not be deleted — they are published, verified or already used.`);
                say(parts.join(' '));

                picks().forEach((box) => { box.checked = false; });
                refresh();
            } catch (error) {
                say(error.message || 'That did not go through. Reload the page and try again.');
            } finally {
                bar.querySelectorAll('button').forEach((b) => { b.disabled = false; });
            }
        });

        /* ---- Bulk archive: off the feed for good, history kept. ---- */

        const bulkArchiveUrl = @json(route('admin.questions.archive.bulk'));

        document.getElementById('bulk-archive')?.addEventListener('click', async () => {
            const ids = picks().map((box) => Number(box.dataset.pick));
            if (ids.length === 0) return;

            if (!confirm(`Archive ${ids.length} question(s)? They stop being served, but past answers and reports keep them.`)) return;

            bar.querySelectorAll('button').forEach((b) => { b.disabled = true; });
            say('');

            try {
                const response = await fetch(bulkArchiveUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                    credentials: 'same-origin',
                    body: JSON.stringify({ ids }),
                });

                if (!response.ok) {
                    const problem = await response.json().catch(() => null);
                    throw new Error(problem?.message ?? `Request failed (${response.status})`);
                }

                const result = await response.json();

                result.archived.forEach((id) => {
                    const chip = table.querySelector(`[data-row="${id}"] [data-status-chip]`);
                    if (!chip) return;
                    chip.className = 'rounded px-2 py-0.5 text-xs font-medium bg-slate-200 text-slate-700';
                    chip.textContent = 'Archived';
                });

                const parts = [`${result.archived.length} question(s) archived.`];
                if (result.refused > 0) parts.push(`${result.refused} could not be archived.`);
                say(parts.join(' '));

                picks().forEach((box) => { box.checked = false; });
                refresh();
            } catch (error) {
                say(error.message || 'That did not go through. Reload the page and try again.');
            } finally {
                bar.querySelectorAll('button').forEach((b) => { b.disabled = false; });
            }
        });

        /* ---- Expand: one question's options, fetched when opened. ---- */

        const COLUMNS = table.querySelectorAll('thead th').length;

        table.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-expand]');
            if (!button) return;

            const id = button.dataset.expand;
            const open = button.getAttribute('aria-expanded') === 'true';
            let panel = document.getElementById(`details-${id}`);

            button.setAttribute('aria-expanded', String(!open));
            button.querySelector('[data-chevron]')?.classList.toggle('rotate-180', !open);

            if (open) {
                if (panel) panel.hidden = true;
                return;
            }

            // Fetched once; closing and reopening just shows it again.
            if (panel) {
                panel.hidden = false;
                return;
            }

            panel = document.createElement('tr');
            panel.id = `details-${id}`;
            panel.className = 'bg-slate-50';
            panel.innerHTML = `<td colspan="${COLUMNS}" class="px-4 py-4 pl-24 text-sm text-slate-500">Loading…</td>`;
            button.closest('tr').after(panel);

            try {
                const response = await fetch(button.dataset.url, {
                    headers: { 'Accept': 'text/html' },
                    credentials: 'same-origin',
                });

                if (!response.ok) throw new Error(`Request failed (${response.status})`);

                panel.firstElementChild.innerHTML = await response.text();
                panel.firstElementChild.classList.remove('text-slate-500');
            } catch (error) {
                panel.firstElementChild.textContent = 'Could not load this question. Try again.';
                // Forget the failed panel so the next click retries.
                panel.remove();
                button.setAttribute('aria-expanded', 'false');
                button.querySelector('[data-chevron]')?.classList.remove('rotate-180');
                say(error.message || 'Could not load the question details.');
            }
        });
    })();
</script>

@include('admin.questions.partials.bulk-edit')

@endsection
