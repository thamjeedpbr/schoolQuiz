{{--
    "Edit selected…" - one panel for every field a batch of questions can share.

    Tick a row to change that field; anything left unticked is left alone on
    every question. Hand-built rather than <x-admin.field>, because that
    component uses the field name as the element id and the filter form above
    already owns `grade_id`, `subject_id` and the rest.

    The server decides what each question may take (see BulkEditQuestions) and
    says how many it skipped and why; this panel only collects the choices.
--}}
@php
    $control = 'block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm disabled:bg-slate-100 disabled:text-slate-400';
    $rows = [
        'grade_id' => ['Class', ['' => 'Any class (everyone)'] + $grades,
            'A Malayalam/English twin moves with it.'],
        'difficulty' => ['Difficulty', $difficulties, 'Twins move with it.'],
        'exam_category_id' => ['Exam category', ['' => 'None'] + $examCategories, 'Twins move with it.'],
        'level_id' => ['XP level', ['' => 'Any level'] + $levels,
            'Pinned to one level, exact match. Skipped for questions in a daily quiz. Twins move with it.'],
        'is_premium' => ['Premium', ['1' => 'Premium (subscribers only)', '0' => 'Free'],
            'Making a question premium skips any that are in a daily quiz.'],
        'is_general' => ['Shown in the feed', ['1' => 'Yes — in the feed and in its sets', '0' => 'No — only inside its sets'], null],
        'show_explanation' => ['Explanation after answering', ['1' => 'Show it', '0' => 'Hide it'],
            'Only shown at all while explanations are switched on under Settings.'],
    ];
@endphp

<dialog id="bulk-edit" class="m-auto w-[calc(100%-2rem)] max-w-2xl rounded-lg p-0 shadow-xl backdrop:bg-slate-900/40">
    <form method="dialog" id="bulk-edit-form" class="flex max-h-[85vh] flex-col">
        <div class="border-b border-slate-200 px-5 py-4">
            <h2 class="text-base font-semibold text-slate-900">
                Edit <span data-edit-count>0</span> selected question(s)
            </h2>
            <p class="mt-1 text-sm text-slate-500">Tick what to change. Anything left unticked stays as it is.</p>
        </div>

        <div class="flex-1 space-y-3 overflow-y-auto px-5 py-4">
            @foreach ($rows as $field => [$label, $options, $help])
                <div class="grid items-start gap-2 sm:grid-cols-[11rem_1fr]">
                    <label class="flex items-center gap-2 pt-2 text-sm font-medium text-slate-700">
                        <input type="checkbox" class="rounded border-slate-300" data-edit-toggle="{{ $field }}">
                        {{ $label }}
                    </label>
                    <div>
                        <select class="{{ $control }}" data-edit-value="{{ $field }}" disabled aria-label="{{ $label }}">
                            @foreach ($options as $value => $text)
                                <option value="{{ $value }}">{{ $text }}</option>
                            @endforeach
                        </select>
                        @if ($help)<p class="mt-1 text-xs text-slate-500">{{ $help }}</p>@endif
                    </div>
                </div>
            @endforeach

            {{-- Subject and topic travel together: a topic belongs to one subject. --}}
            <div class="grid items-start gap-2 sm:grid-cols-[11rem_1fr]">
                <label class="flex items-center gap-2 pt-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" class="rounded border-slate-300" data-edit-toggle="subject_id">
                    Subject &amp; topic
                </label>
                <div class="grid gap-2 sm:grid-cols-2">
                    <select class="{{ $control }}" data-edit-value="subject_id" disabled aria-label="Subject">
                        @foreach ($subjects as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </select>
                    <select class="{{ $control }}" data-edit-topic disabled aria-label="Topic">
                        <option value="">No topic</option>
                        @foreach ($topics as $value => $text)
                            <option value="{{ $value }}" data-subject="{{ $topicSubjects[$value] ?? '' }}">{{ $text }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-slate-500 sm:col-span-2">Twins move with it.</p>
                </div>
            </div>

            <div class="grid items-start gap-2 sm:grid-cols-[11rem_1fr]">
                <label class="flex items-center gap-2 pt-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" class="rounded border-slate-300" data-edit-toggle="year">
                    Year
                </label>
                <div>
                    <input type="number" min="1990" max="{{ date('Y') + 1 }}" class="{{ $control }}"
                           data-edit-value="year" disabled placeholder="Leave empty to clear" aria-label="Year">
                </div>
            </div>

            <div class="grid items-start gap-2 sm:grid-cols-[11rem_1fr]">
                <label class="flex items-center gap-2 pt-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" class="rounded border-slate-300" data-edit-toggle="source">
                    Source
                </label>
                <div>
                    <input type="text" maxlength="150" class="{{ $control }}"
                           data-edit-value="source" disabled placeholder="e.g. LSS 2024 paper — empty clears it" aria-label="Source">
                </div>
            </div>

            <div class="border-t border-slate-100 pt-3"></div>

            {{-- Sets: membership, not a column, so these are sent apart from the rest. --}}
            <div class="grid items-start gap-2 sm:grid-cols-[11rem_1fr]">
                <label class="flex items-center gap-2 pt-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" class="rounded border-slate-300" data-edit-toggle="add_group_id">
                    Add to set
                </label>
                <div>
                    <select class="{{ $control }}" data-edit-value="add_group_id" disabled aria-label="Add to set">
                        @foreach ($groupOptions as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-slate-500">Questions in the other medium are skipped. Added at the end of the set.</p>
                </div>
            </div>

            <div class="grid items-start gap-2 sm:grid-cols-[11rem_1fr]">
                <label class="flex items-center gap-2 pt-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" class="rounded border-slate-300" data-edit-toggle="remove_group_id">
                    Remove from set
                </label>
                <div>
                    <select class="{{ $control }}" data-edit-value="remove_group_id" disabled aria-label="Remove from set">
                        @foreach ($groupOptions as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <p data-edit-error hidden class="rounded bg-rose-50 px-3 py-2 text-sm text-rose-800"></p>
        </div>

        <div class="flex items-center justify-end gap-3 border-t border-slate-200 bg-slate-50 px-5 py-3">
            <button type="button" data-edit-cancel class="text-sm text-slate-600 underline">Cancel</button>
            <button type="button" data-edit-apply
                    class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700 disabled:opacity-50">
                Apply
            </button>
        </div>
    </form>
</dialog>

<script>
    (() => {
        const dialog = document.getElementById('bulk-edit');
        const open = document.getElementById('bulk-edit-open');
        if (!dialog || !open) return;

        const url = @json(route('admin.questions.update.bulk'));
        const token = document.querySelector('meta[name="csrf-token"]')?.content
            ?? document.querySelector('input[name="_token"]')?.value;

        const error = dialog.querySelector('[data-edit-error]');
        const apply = dialog.querySelector('[data-edit-apply]');
        const subject = dialog.querySelector('[data-edit-value="subject_id"]');
        const topic = dialog.querySelector('[data-edit-topic]');

        // Columns that may be cleared: an empty choice means null, not "leave it".
        const NULLABLE = ['grade_id', 'exam_category_id', 'level_id', 'year', 'source'];
        const GROUPS = ['add_group_id', 'remove_group_id'];

        const ids = () => [...document.querySelectorAll('[data-pick]:checked')].map((box) => Number(box.dataset.pick));

        function showError(message) {
            error.textContent = message;
            error.hidden = message === '';
        }

        // The topic list shows only the chosen subject's topics.
        function filterTopics() {
            [...topic.options].forEach((option) => {
                if (option.value === '') return;
                option.hidden = option.dataset.subject !== subject.value;
            });
            if (topic.selectedOptions[0]?.hidden) topic.value = '';
        }

        subject.addEventListener('change', filterTopics);

        dialog.querySelectorAll('[data-edit-toggle]').forEach((toggle) => {
            toggle.addEventListener('change', () => {
                const field = toggle.dataset.editToggle;
                const input = dialog.querySelector(`[data-edit-value="${field}"]`);
                if (input) input.disabled = !toggle.checked;
                if (field === 'subject_id') topic.disabled = !toggle.checked;
            });
        });

        open.addEventListener('click', () => {
            dialog.querySelector('[data-edit-count]').textContent = String(ids().length);
            showError('');
            filterTopics();
            dialog.showModal();
        });

        dialog.querySelector('[data-edit-cancel]').addEventListener('click', () => dialog.close());

        apply.addEventListener('click', async () => {
            const changes = {};
            const body = { ids: ids(), changes };

            dialog.querySelectorAll('[data-edit-toggle]:checked').forEach((toggle) => {
                const field = toggle.dataset.editToggle;
                const raw = dialog.querySelector(`[data-edit-value="${field}"]`).value.trim();

                if (GROUPS.includes(field)) {
                    body[field] = Number(raw);
                } else if (field === 'subject_id') {
                    changes.subject_id = Number(raw);
                    changes.topic_id = topic.value === '' ? null : Number(topic.value);
                } else if (field === 'source') {
                    changes.source = raw === '' ? null : raw;
                } else if (NULLABLE.includes(field)) {
                    changes[field] = raw === '' ? null : Number(raw);
                } else if (field === 'is_premium' || field === 'is_general' || field === 'show_explanation') {
                    changes[field] = raw === '1';
                } else {
                    changes[field] = raw;
                }
            });

            if (Object.keys(changes).length === 0 && !GROUPS.some((g) => g in body)) {
                showError('Tick at least one thing to change.');
                return;
            }

            apply.disabled = true;
            showError('');

            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                    credentials: 'same-origin',
                    body: JSON.stringify(body),
                });

                const result = await response.json().catch(() => null);

                if (!response.ok) throw new Error(result?.message ?? `Request failed (${response.status})`);

                // Class, subject and difficulty are drawn in the rows; the server
                // flashed the summary, so a reload shows both, filters intact.
                window.location.reload();
            } catch (problem) {
                showError(problem.message || 'That did not go through. Reload the page and try again.');
                apply.disabled = false;
            }
        });
    })();
</script>
