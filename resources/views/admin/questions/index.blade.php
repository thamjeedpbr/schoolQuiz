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
    <a href="{{ route('admin.questions.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add question
    </a>
@endsection

@section('content')
    <form method="GET" class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.field name="search" label="Search text" :value="request('search')" />
        <x-admin.field name="medium" label="Medium" type="select" :options="$mediums" :value="request('medium')" placeholder="Any medium" />
        <x-admin.field name="status" label="Status" type="select" :options="$statuses" :value="request('status')" placeholder="Any status" />
        {{-- "none" finds the class-less ones, which is otherwise impossible: an
             empty filter means "do not filter", not "has no class". --}}
        <x-admin.field name="grade_id" label="Class" type="select"
                       :options="['none' => 'No class (everyone)'] + $grades"
                       :value="request('grade_id')" placeholder="Any class" />
        <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjects" :value="request('subject_id')" placeholder="Any subject" />
        <x-admin.field name="type" label="Type" type="select" :options="$types" :value="request('type')" placeholder="Any type" />
        <x-admin.field name="difficulty" label="Difficulty" type="select" :options="$difficulties" :value="request('difficulty')" placeholder="Any difficulty" />
        <x-admin.field name="level_id" label="XP level" type="select" :options="$levels" :value="request('level_id')" placeholder="Any level" />

        {{-- Part of the filter form, so changing it keeps every other filter -
             a separate control would have had to re-post them all by hand. --}}
        <x-admin.field name="per_page" label="Rows" type="select" required
                       :options="$perPageOptions" :value="$perPage" />

        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.questions.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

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
             class="flex items-center gap-3 rounded border border-slate-300 bg-white px-3 py-2 shadow-sm">
            <span class="text-sm text-slate-600"><span id="bulk-count">0</span> selected</span>
            <button type="button" data-bulk="active"
                    class="rounded bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-500">
                Publish
            </button>
            <button type="button" data-bulk="inactive"
                    class="rounded bg-amber-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-amber-500">
                Unpublish
            </button>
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
                    <th class="px-4 py-2.5 font-medium">Question</th>
                    <th class="px-4 py-2.5 font-medium">Class / Subject</th>
                    <th class="px-4 py-2.5 font-medium">Type</th>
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
                        <td class="px-4 py-2.5 max-w-md">
                            <a href="{{ route('admin.questions.edit', $question) }}" class="text-slate-800 hover:underline">
                                {{ \Illuminate\Support\Str::limit($question->body, 80) }}
                            </a>
                            @if ($question->translation_group_id)
                                <span class="ml-1 text-xs text-slate-400">linked</span>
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
                            <br>
                            <span class="text-xs">{{ $question->subject?->translate('name') }}</span>
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap text-slate-600">
                            {{ $question->type->label() }}<br>
                            <span class="text-xs">{{ $question->difficulty->label() }}</span>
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
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            {{-- Still a real form, so the screen works with JS off.
                                 The script below intercepts the submit and swaps the
                                 chip in place instead of reloading. --}}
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
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center text-slate-500">No questions match those filters.</td>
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
    })();
</script>

@endsection
