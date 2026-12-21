@extends('admin.layout')

@section('title', 'Import questions')
@section('heading', 'Import questions from Excel')
@section('subheading', 'A batch of past papers in one upload. Everything lands as a draft until somebody publishes it.')

@section('actions')
    <a href="{{ route('admin.questions.index') }}" class="text-sm text-slate-600 hover:underline">
        &larr; Question bank
    </a>
@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">

            {{-- The result of the last upload, if there was one. --}}
            @if (session('import_summary'))
                <div @class([
                    'rounded-lg border p-4',
                    'border-emerald-200 bg-emerald-50' => session('import_imported') > 0,
                    'border-amber-200 bg-amber-50' => session('import_imported') === 0,
                ])>
                    <p class="font-medium text-slate-900">{{ session('import_summary') }}</p>

                    @if (session('import_imported') > 0)
                        <p class="mt-1 text-sm text-slate-600">
                            Imported questions are <strong>drafts</strong> — review and publish them
                            from the <a href="{{ route('admin.questions.index', ['status' => 'draft']) }}"
                            class="text-indigo-600 hover:underline">question bank</a>.
                        </p>
                    @endif

                    @if (session('import_errors'))
                        <p class="mt-3 text-sm font-medium text-slate-900">
                            Rows that were skipped — fix these lines in your sheet and upload again.
                            Re-uploading updates rather than duplicates, so the rows that worked are safe:
                        </p>
                        <ul class="mt-1 max-h-56 list-inside list-disc overflow-y-auto text-sm text-slate-700">
                            @foreach (session('import_errors') as $row => $reason)
                                <li><span class="font-mono font-medium">row {{ $row }}</span> — {{ $reason }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            {{-- Offered before the template, because an editor who has no
                 questions written yet needs this more than a blank sheet. --}}
            <div class="rounded-lg border border-indigo-200 bg-indigo-50/50 p-5">
                <h2 class="text-base font-semibold text-slate-900">Don't have the questions yet?</h2>
                <p class="mt-1 text-sm text-slate-600">
                    Build a prompt for your class, subject, language and difficulty, paste it into
                    ChatGPT or Gemini, and paste the answer straight into your sheet — it comes
                    back in these exact columns. No API key needed.
                </p>

                <a href="{{ route('admin.questions.import.prompt') }}"
                   class="mt-3 inline-block rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">
                    Build a prompt
                </a>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="text-base font-semibold text-slate-900">1 · Download the template</h2>
                <p class="mt-1 text-sm text-slate-600">
                    It contains one filled-in example row for each question type — MCQ,
                    true/false, fill-in-the-blank and match. Keep the header row, replace the
                    examples with your questions.
                </p>

                <a href="{{ route('admin.questions.import.template') }}"
                   class="mt-3 inline-block rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                    Download template (.xlsx)
                </a>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="text-base font-semibold text-slate-900">2 · Upload the filled sheet</h2>
                <p class="mt-1 text-sm text-slate-600">
                    .xlsx or .csv, up to 10&nbsp;MB. A bad row is skipped and reported by line
                    number — it never stops the rest of the file.
                </p>

                <form method="POST" action="{{ route('admin.questions.import.store') }}"
                      enctype="multipart/form-data" class="mt-3 flex flex-wrap items-center gap-3">
                    @csrf
                    <input type="file" name="file" accept=".xlsx,.xls,.csv" required
                           class="text-sm text-slate-700 file:mr-3 file:rounded file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-medium hover:file:bg-slate-200">

                    <button class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">
                        Import
                    </button>
                </form>

                @error('file')
                    <p class="mt-2 text-sm text-rose-600">{{ $message }}</p>
                @enderror
            </div>
        </div>

        {{-- The column reference. On the page, not in a PDF nobody keeps. --}}
        <div class="space-y-6">
            <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Columns</h2>

                <dl class="space-y-2.5">
                    <div>
                        <dt class="font-mono font-medium text-slate-900">medium <span class="text-rose-600">*</span></dt>
                        <dd class="text-slate-600"><code>ml</code> or <code>en</code>. One language per row — the Malayalam and English versions of a question are two rows.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">class</dt>
                        <dd class="text-slate-600">
                            1–10, or <strong>leave it blank</strong> for a question that suits
                            any child — general knowledge, current affairs, reasoning. A blank
                            class is served to every student whatever their own class, so it
                            does not need copying once per class.
                        </dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">subject <span class="text-rose-600">*</span></dt>
                        <dd class="text-slate-600">A code or name from the list below.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">type</dt>
                        <dd class="text-slate-600"><code>mcq</code> (default), <code>true_false</code>, <code>image_identify</code>, <code>match</code>, <code>fill_blank</code>.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">difficulty</dt>
                        <dd class="text-slate-600"><code>easy</code> (default), <code>medium</code>, <code>hard</code>.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">question <span class="text-rose-600">*</span></dt>
                        <dd class="text-slate-600">The question text. <span class="font-mono">explanation</span> is optional and shown after answering.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">option_1 … option_6 + correct</dt>
                        <dd class="text-slate-600">
                            For mcq and true/false. Fill at least two options; put the right
                            option's number in <span class="font-mono">correct</span> —
                            <code>1</code>, or <code>1,3</code> when more than one is right.
                            <span class="mt-1 block">
                                A student has to tick <strong>every</strong> correct option and no
                                others to score, so a two-answer question is a good deal harder
                                than it looks. Use it deliberately.
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">blanks</dt>
                        <dd class="text-slate-600">Fill-in-the-blank only: every accepted answer, comma separated. Not case sensitive.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">pair_1 … pair_5</dt>
                        <dd class="text-slate-600">Match only: one pair per cell as <code>left | right</code>. At least two pairs.</dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">group</dt>
                        <dd class="text-slate-600">
                            Ties the <strong>two language versions of one question</strong>
                            together. Put the same word — <code>KERALA-CAPITAL</code>, or
                            anything — on the Malayalam row and the English row.
                            <span class="mt-1 block">
                                A child is served whichever row matches their medium, and
                                answering it retires the other, so switching medium never
                                shows them the same question twice. Leave it blank for a
                                question that exists in one language only.
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">question_group</dt>
                        <dd class="text-slate-600">
                            <strong>Not the same as <code>group</code>.</strong> This files the
                            question under a named set — a reading passage or a video — and is
                            matched on the set's <strong>name</strong>, exactly as it is spelled
                            on the Question groups screen, in the same medium as the row.
                            <span class="mt-1 block">
                                The set has to exist already. A name that does not match is a
                                rejected row, not a silent skip: a comprehension question that
                                quietly missed its passage would be served on its own.
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">general</dt>
                        <dd class="text-slate-600">
                            <code>no</code> keeps the question out of the ordinary practice
                            feed, so it is only ever asked inside its set. Use it for anything
                            unanswerable on its own — “what did the passage say?”.
                            <span class="mt-1 block">Blank means yes, which is right for ordinary questions.</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">level</dt>
                        <dd class="text-slate-600">
                            The <strong>level number</strong> from the Levels screen. Blank —
                            the usual answer — means any level.
                            <span class="mt-1 block">
                                A number pins the question to students on <strong>exactly</strong>
                                that level. Levels climb on their own as a child earns points, so
                                anything they have not answered by the time they level up stops
                                being served to them.
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="font-mono font-medium text-slate-900">exam · year · source</dt>
                        <dd class="text-slate-600">Optional tags — <code>LSS</code>, <code>USS</code>, the paper's year, where it came from.</dd>
                    </div>
                </dl>

                <p class="mt-4 rounded bg-slate-50 p-3 text-xs text-slate-600">
                    Header names are matched loosely — <code>School Code</code>,
                    <code>school_code</code> and <code>SCHOOL CODE</code> all work. A row with
                    the same question text, class and medium as an existing question
                    <strong>updates it</strong> rather than creating a duplicate.
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                <h2 class="mb-2 text-base font-semibold text-slate-900">Subject codes</h2>
                <ul class="space-y-1 font-mono text-xs text-slate-700">
                    @foreach ($subjectCodes as $code)
                        <li>{{ $code }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
@endsection
