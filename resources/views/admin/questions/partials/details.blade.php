{{-- One question, expanded in the listing: the options with the right ones
     marked, or the pairs / accepted answers for the types without options.
     Fetched only when the row is opened - see QuestionController::details(). --}}
@php $payload = $question->payload ?? []; @endphp

<div class="grid gap-4 text-sm lg:grid-cols-[2fr_1fr]">
    <div>
        <p class="whitespace-pre-line text-slate-900">{{ $question->body }}</p>

        @if ($image = $question->imageUrl())
            <img src="{{ $image }}" alt="" class="mt-3 max-h-48 rounded border border-slate-200">
        @endif

        @if ($question->type->usesOptions())
            <ol class="mt-3 grid gap-1.5 sm:grid-cols-2">
                @forelse ($question->options as $option)
                    <li @class([
                        'flex flex-wrap items-start gap-x-2 rounded border px-3 py-2',
                        'border-emerald-300 bg-emerald-50 text-emerald-900' => $option->is_correct,
                        'border-slate-200 bg-white text-slate-700' => ! $option->is_correct,
                    ])>
                        <span class="font-mono text-xs text-slate-400">{{ chr(65 + $loop->index) }}</span>
                        <span class="min-w-0 flex-1 basis-24">{{ $option->body }}</span>
                        @if ($option->is_correct)
                            <span class="shrink-0 text-xs font-semibold text-emerald-700">✓ Correct</span>
                        @endif
                    </li>
                @empty
                    <li class="text-amber-700">This question has no options yet.</li>
                @endforelse
            </ol>
        @elseif ($question->type === \App\Enums\QuestionType::Match)
            <table class="mt-3 w-full max-w-lg border border-slate-200 text-left">
                <thead class="bg-slate-100 text-xs text-slate-600">
                <tr><th class="px-3 py-1.5 font-medium">Left</th><th class="px-3 py-1.5 font-medium">Matches</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                @forelse ($payload['pairs'] ?? [] as $pair)
                    <tr>
                        <td class="px-3 py-1.5 whitespace-normal">{{ $pair['left'] ?? '' }}</td>
                        <td class="px-3 py-1.5 whitespace-normal font-medium text-emerald-800">{{ $pair['right'] ?? '' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="2" class="px-3 py-1.5 text-amber-700">No pairs yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        @elseif ($question->type === \App\Enums\QuestionType::FillBlank)
            <ul class="mt-3 grid gap-1.5">
                @forelse ($payload['blanks'] ?? [] as $blank)
                    <li class="rounded border border-emerald-300 bg-emerald-50 px-3 py-2 text-emerald-900">
                        <span class="text-xs text-slate-500">Blank {{ $blank['position'] ?? $loop->iteration }}:</span>
                        {{ implode(' / ', (array) ($blank['accepted'] ?? [])) }}
                        @if ($blank['case_sensitive'] ?? false)
                            <span class="ml-1 text-xs text-slate-500">(case-sensitive)</span>
                        @endif
                    </li>
                @empty
                    <li class="text-amber-700">No blanks yet.</li>
                @endforelse
            </ul>
        @endif
    </div>

    <dl class="grid content-start gap-2 text-xs text-slate-600">
        @if ($question->explanation)
            <div>
                <dt class="font-medium text-slate-800">Explanation</dt>
                <dd class="mt-0.5 whitespace-pre-line">{{ $question->explanation }}</dd>
            </div>
        @endif
        <div>
            <dt class="font-medium text-slate-800">Points</dt>
            {{-- pointsValue(): an empty points field means the difficulty default. --}}
            <dd>{{ $question->pointsValue() }}@if ($question->points === null) <span class="text-slate-400">(default for {{ strtolower($question->difficulty->label()) }})</span>@endif</dd>
        </div>
        @if ($question->served_count > 0)
            <div>
                <dt class="font-medium text-slate-800">Answered</dt>
                <dd>
                    Served {{ number_format($question->served_count) }} ·
                    {{ number_format($question->correct_count) }} right ·
                    {{ number_format($question->wrong_count) }} wrong
                </dd>
            </div>
        @endif
    </dl>
</div>
