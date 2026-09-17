@extends('admin.layout')

@section('title', 'Build a prompt')
@section('heading', 'Build a prompt for ChatGPT or Gemini')
@section('subheading', 'Choose what you need, copy the prompt, paste it into any AI chat, then upload the Excel file it gives back.')

@section('actions')
    <a href="{{ route('admin.questions.import.form') }}" class="text-sm text-slate-600 hover:underline">
        &larr; Import from Excel
    </a>
@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">

            {{-- Everything is GET, so the built prompt is a shareable URL and
                 changing one field is an ordinary link, not a re-submission. --}}
            <form method="GET" class="space-y-5 rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="text-base font-semibold text-slate-900">1 · What do you need?</h2>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.field name="count" label="How many questions" type="number"
                                   :value="request('count', 20)" required />

                    <x-admin.field name="type" label="Question type" type="select" required
                                   :options="$types" :value="request('type', 'mcq')"
                                   help="Image identification is left out — no AI can supply the picture." />
                </div>

                <x-admin.field name="output" label="What the AI sends back" type="select" required
                               :options="$outputs" :value="$output"
                               help="Pick the table if your chat cannot create files — the prompt still falls back to one if it can't." />

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.field name="subject_id" label="Subject" type="select" required
                                   :options="$subjects" :value="request('subject_id', $selectedSubject?->id)" />

                    <x-admin.field name="difficulty" label="Difficulty" type="select" required
                                   :options="$difficulties" :value="request('difficulty', 'easy')" />
                </div>

                <div>
                    <span class="block text-sm font-medium text-slate-700">Languages</span>
                    <div class="mt-1 flex flex-wrap gap-4">
                        @foreach ($mediums as $value => $label)
                            <label class="flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="mediums[]" value="{{ $value }}"
                                       @checked(in_array($value, request('mediums', ['ml']), true))
                                       class="rounded border-slate-300">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-1 text-xs text-slate-500">
                        Tick both and the prompt asks for two rows per question — the same question
                        in each language, tied together by a <span class="font-mono">group</span>
                        code so a child never meets it twice.
                    </p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.field name="grade_id" label="Class" type="select"
                                   :options="$grades" :value="request('grade_id')"
                                   placeholder="— Any class —"
                                   help="Leave on “Any class” for general knowledge served to every student." />

                    <x-admin.field name="topic_id" label="Topic" type="select"
                                   :options="$topics" :value="request('topic_id')" />
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <x-admin.field name="exam_category_id" label="Exam pattern" type="select"
                                   :options="$examCategories" :value="request('exam_category_id')" />

                    <x-admin.field name="year" label="Year" type="number" :value="request('year')" />

                    <x-admin.field name="source" label="Source tag" :value="request('source')" />
                </div>

                <x-admin.field name="level_id" label="XP level" type="select"
                               :options="$levels" :value="request('level_id')"
                               placeholder="— Any level —"
                               help="Pins every generated question to one level. Leave on “Any level” unless you mean it — a pinned question is only ever served to students on exactly that level." />

                <x-admin.field name="question_group_id" label="Question set" type="select"
                               :options="$questionGroups" :value="request('question_group_id')"
                               placeholder="— Not part of a set —"
                               help="Choosing a set puts its passage in the prompt and tells the model to write questions answerable from that and nothing else. The pasted rows file themselves back under it." />

                <x-admin.field name="instructions" label="Extra instructions" type="textarea" :rows="2"
                               :value="request('instructions')"
                               help="A chapter, a theme, anything to avoid — added to the prompt as written." />

                <button class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">
                    Build the prompt
                </button>
            </form>

            @if ($prompt === null)
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700">
                    No subjects exist yet, so there is nothing to write questions about.
                    Add one under <strong>Content → Subjects</strong> first.
                </div>
            @else
                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-base font-semibold text-slate-900">2 · Copy this</h2>
                        <button type="button" id="copy-prompt"
                                class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                            Copy prompt
                        </button>
                    </div>

                    <p class="mb-2 text-sm text-slate-600">
                        Edit it first if you like — it is just text.
                    </p>

                    {{-- Editable on purpose: the builder gets you 95% of the way and
                         the last 5% is knowing your own syllabus. --}}
                    <textarea id="prompt" rows="18" spellcheck="false"
                              class="block w-full rounded border border-slate-300 p-3 font-mono text-xs leading-relaxed text-slate-800 focus:outline-none focus:ring-2 focus:ring-slate-400">{{ $prompt }}</textarea>
                </div>
            @endif
        </div>

        <div class="space-y-6">
            <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                <h2 class="mb-3 text-base font-semibold text-slate-900">What to do with it</h2>
                <ol class="list-inside list-decimal space-y-2 text-slate-600">
                    <li>Copy the prompt and paste it into ChatGPT, Gemini, Claude — any of them.</li>
                    @if ($output === \App\Services\Import\ImportPromptBuilder::OUTPUT_FILE)
                        <li>It builds an <span class="font-mono">.xlsx</span> in the template's format.
                            Download it.</li>
                        <li>If it replies with a table instead, paste that into a blank spreadsheet
                            and save it as <span class="font-mono">.xlsx</span>.</li>
                    @else
                        <li>It answers with a table. Select the whole answer and copy it.</li>
                        <li>Paste into a blank spreadsheet. It lands in
                            <strong>separate columns</strong> by itself, headers and all.
                            Save as <span class="font-mono">.xlsx</span>.</li>
                    @endif
                    <li>Upload it on the
                        <a href="{{ route('admin.questions.import.form') }}" class="text-indigo-600 hover:underline">import screen</a>.</li>
                </ol>

                <p class="mt-3 rounded bg-slate-50 p-3 text-xs text-slate-600">
                    You do not need the downloadable template for this. The prompt asks for the
                    column names the importer reads, and only the ones this question type
                    actually uses — column order does not matter and missing columns are fine.
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                <h2 class="mb-3 text-base font-semibold text-slate-900">If the columns come out wrong</h2>
                <p class="mb-2 text-slate-600">
                    A file with a title row above the headers, or the questions on a second sheet,
                    imports nothing — the importer reads row 1 of the first sheet. Ask it to
                    <em>“put the header in row 1 of a single sheet”</em>.
                </p>
                <p class="text-slate-600">
                    Everything landing in one column means the AI used commas or spaces instead of
                    tabs. Ask it: <em>“send that again as tab-separated values, tabs between
                    columns, nothing else”</em> — it is the one instruction models drop.
                </p>
                <p class="mt-2 text-slate-600">
                    Nothing is lost either way: <strong>check the sheet before uploading</strong>,
                    and remember every imported question lands as a draft, so a bad batch never
                    reaches a student.
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                <h2 class="mb-2 text-base font-semibold text-slate-900">Have an API key?</h2>
                <p class="text-slate-600">
                    <a href="{{ route('admin.ai.generate') }}" class="text-indigo-600 hover:underline">Generate with AI</a>
                    does all of this inside the panel — no copying, and a review screen before
                    anything is saved.
                </p>
            </div>
        </div>
    </div>

    <script>
        (() => {
            const button = document.getElementById('copy-prompt');
            const field = document.getElementById('prompt');

            if (!button || !field) return;

            button.addEventListener('click', async () => {
                // navigator.clipboard needs a secure context; plain http://
                // localhost counts, but a LAN IP does not - hence the fallback.
                try {
                    await navigator.clipboard.writeText(field.value);
                } catch {
                    field.select();
                    document.execCommand('copy');
                }

                const original = button.textContent;
                button.textContent = 'Copied';
                setTimeout(() => { button.textContent = original; }, 1500);
            });
        })();
    </script>
@endsection
