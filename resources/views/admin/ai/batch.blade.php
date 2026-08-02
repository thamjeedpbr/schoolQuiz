@extends('admin.layout')

@section('title', 'AI batch #'.$batch->id)
@section('heading', 'Review generated questions')
@section('subheading',
    $batch->count.' × '.($batch->subject?->translate('name') ?? '—')
    .' · '.($batch->grade ? 'Class '.$batch->grade->number : 'Any class')
    .' · '.str($batch->difficulty)->title()
    .' · '.$batch->model->name)

@section('actions')
    <a href="{{ route('admin.ai.generate') }}" class="text-sm text-slate-600 hover:underline">
        &larr; Generate
    </a>
@endsection

@section('content')
    @if ($batch->status->isRunning())
        {{-- Still working: a quiet poll, then a reload when it settles. --}}
        <div class="rounded-lg border border-slate-200 bg-white p-10 text-center">
            <div class="mx-auto size-8 animate-spin rounded-full border-2 border-slate-200 border-t-indigo-600"></div>
            <p class="mt-4 font-medium text-slate-900">Writing questions…</p>
            <p class="mt-1 text-sm text-slate-600">
                This runs in the background and usually takes under a minute per ten
                questions. The page refreshes itself — you can leave and come back via
                <a href="{{ route('admin.ai.batches.index') }}" class="text-indigo-600 hover:underline">generation history</a>.
            </p>
        </div>

        <script>
            const poll = setInterval(async () => {
                try {
                    const response = await fetch(@json(route('admin.ai.batches.status', $batch)), {
                        headers: { Accept: 'application/json' },
                    });
                    const { status } = await response.json();

                    if (status !== 'pending' && status !== 'generating') {
                        clearInterval(poll);
                        location.reload();
                    }
                } catch { /* transient - keep polling */ }
            }, 3000);
        </script>

    @elseif ($batch->status === App\Enums\AiBatchStatus::Failed)
        <div class="space-y-4">
            <div class="rounded-lg border border-rose-200 bg-rose-50 p-4">
                <p class="font-medium text-slate-900">Generation failed — nothing was produced.</p>
                @if ($batch->error)
                    <p class="mt-1 whitespace-pre-line text-sm text-slate-700">{{ $batch->error }}</p>
                @endif
                <p class="mt-2 text-sm text-slate-600">
                    Check the model's key on the AI models screen (the “Test” button), then
                    start a new batch — failed batches are never retried automatically,
                    because a retry would spend the tokens again.
                </p>
            </div>

            <form method="POST" action="{{ route('admin.ai.batches.destroy', $batch) }}">
                @csrf @method('DELETE')
                <button class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
                    Dismiss
                </button>
            </form>
        </div>

    @elseif ($batch->status === App\Enums\AiBatchStatus::Confirmed)
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4">
            <p class="font-medium text-slate-900">
                {{ count($batch->confirmed_question_ids ?? []) }} questions from this batch are in the bank as drafts.
            </p>
            <p class="mt-1 text-sm text-slate-600">
                Review and publish them from the
                <a href="{{ route('admin.questions.index', ['status' => 'draft']) }}"
                   class="text-indigo-600 hover:underline">question bank</a>.
            </p>
        </div>

    @elseif ($batch->status === App\Enums\AiBatchStatus::Discarded)
        <div class="rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-600">
            This batch was discarded — nothing entered the bank.
        </div>

    @else
        {{-- Ready (or partially failed): the review. --}}
        @php
            $drafts = collect($batch->drafts ?? []);
            $bilingual = count($batch->mediums) > 1;
        @endphp

        <form method="POST" action="{{ route('admin.ai.batches.confirm', $batch) }}" class="space-y-6">
            @csrf

            @if ($batch->status === App\Enums\AiBatchStatus::PartiallyFailed && $batch->error)
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm">
                    <p class="font-medium text-slate-900">Some of the batch could not be generated:</p>
                    <p class="mt-1 whitespace-pre-line text-slate-700">{{ $batch->error }}</p>
                    <p class="mt-1 text-slate-600">What survived is below — review it as normal.</p>
                </div>
            @endif

            @if ($errors->any())
                <div class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm">
                    <p class="font-medium text-slate-900">Nothing was saved:</p>
                    <ul class="mt-1 list-inside list-disc text-slate-700">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-sm text-slate-600">
                    {{ $drafts->count() }} questions generated
                    ({{ $drafts->whereNull('problem')->count() }} clean) ·
                    {{ number_format($batch->totalTokens()) }} tokens.
                    Untick anything wrong, fix wording inline, then confirm — ticked
                    questions are saved as <strong>drafts</strong>.
                </p>

                <div class="flex gap-2">
                    <button class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">
                        Add ticked questions to the bank
                    </button>
                </div>
            </div>

            <div class="space-y-4">
                @foreach ($drafts as $draft)
                    @php $key = $draft['key']; @endphp
                    <div @class([
                        'rounded-lg border bg-white p-4',
                        'border-slate-200' => $draft['problem'] === null,
                        'border-rose-300' => $draft['problem'] !== null,
                    ])>
                        <div class="flex items-start gap-3">
                            <input type="checkbox" name="selected[]" value="{{ $key }}"
                                   @checked($draft['problem'] === null)
                                   class="mt-1 rounded border-slate-300">

                            <div class="min-w-0 flex-1 space-y-3">
                                <div class="flex flex-wrap items-center gap-2 text-xs">
                                    <span class="rounded bg-slate-100 px-2 py-0.5 font-mono text-slate-600">{{ $key }}</span>
                                    <span class="rounded bg-slate-100 px-2 py-0.5 text-slate-600">
                                        {{ App\Enums\Medium::from($draft['medium'])->label() }}
                                    </span>
                                    @if ($bilingual && $draft['pair'] !== null)
                                        <span class="rounded bg-indigo-50 px-2 py-0.5 text-indigo-700">pair {{ $draft['pair'] }}</span>
                                    @endif
                                    @if ($draft['problem'] !== null)
                                        <span class="text-rose-600">{{ $draft['problem'] }}</span>
                                    @endif
                                </div>

                                <textarea name="edits[{{ $key }}][body]" rows="2"
                                          class="block w-full rounded border border-slate-300 px-3 py-2 text-sm">{{ $draft['body'] }}</textarea>

                                @if (isset($draft['options']))
                                    <div class="space-y-1.5">
                                        @foreach ($draft['options'] as $index => $option)
                                            <div class="flex items-center gap-2">
                                                <span @class([
                                                    'w-5 shrink-0 text-center text-sm',
                                                    'font-bold text-emerald-600' => $option['is_correct'],
                                                    'text-slate-400' => ! $option['is_correct'],
                                                ])>{{ $option['is_correct'] ? '✓' : chr(65 + $index) }}</span>
                                                <input type="text" name="edits[{{ $key }}][options][{{ $index }}]"
                                                       value="{{ $option['body'] }}"
                                                       @class([
                                                           'block w-full rounded border px-3 py-1.5 text-sm',
                                                           'border-emerald-300 bg-emerald-50' => $option['is_correct'],
                                                           'border-slate-300' => ! $option['is_correct'],
                                                       ])>
                                            </div>
                                        @endforeach
                                    </div>
                                @elseif (isset($draft['payload']['blanks']))
                                    <div>
                                        <span class="text-xs font-medium text-slate-500">Accepted answers (comma separated)</span>
                                        <input type="text" name="edits[{{ $key }}][answers]"
                                               value="{{ implode(', ', $draft['payload']['blanks'][0]['accepted'] ?? []) }}"
                                               class="mt-0.5 block w-full rounded border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-sm">
                                    </div>
                                @elseif (isset($draft['payload']['pairs']))
                                    <ul class="space-y-1 text-sm text-slate-700">
                                        @foreach ($draft['payload']['pairs'] as $pair)
                                            <li class="flex items-center gap-2">
                                                <span class="rounded bg-slate-50 px-2 py-0.5">{{ $pair['left'] }}</span>
                                                <span class="text-slate-400">→</span>
                                                <span class="rounded bg-emerald-50 px-2 py-0.5">{{ $pair['right'] }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif

                                <div>
                                    <span class="text-xs font-medium text-slate-500">Explanation (shown after answering)</span>
                                    <textarea name="edits[{{ $key }}][explanation]" rows="2"
                                              class="mt-0.5 block w-full rounded border border-slate-300 px-3 py-1.5 text-sm">{{ $draft['explanation'] }}</textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="flex items-center justify-between">
                <button class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">
                    Add ticked questions to the bank
                </button>
            </div>
        </form>

        <form method="POST" action="{{ route('admin.ai.batches.destroy', $batch) }}" class="mt-4"
              onsubmit="return confirm('Discard the whole batch? Nothing will be added to the bank.')">
            @csrf @method('DELETE')
            <button class="text-sm text-rose-600 hover:underline">Discard the whole batch</button>
        </form>
    @endif
@endsection
