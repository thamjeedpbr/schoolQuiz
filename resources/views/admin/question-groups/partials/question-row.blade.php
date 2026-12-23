{{--
    One question in a group: what it says, whether students can see it, and
    everything that can be done to it. "View" is a native <details>, so the
    options and the right answer open in place with no script.

    Its buttons belong to forms printed after the list (`form="…"`), because
    HTML forbids nesting one form inside another.
--}}
@php
    $isLive = $question->isServable();
    $isVerified = $question->isVerified();
    $isDraft = $question->status === \App\Enums\ContentStatus::Draft;
    $button = 'rounded border px-2.5 py-1 text-xs font-medium';
    $plain = 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100';
@endphp

<li class="px-5 py-4 hover:bg-slate-50/60">
    <div class="flex items-start gap-3">
        <input type="checkbox" form="review-questions" name="questions[]" value="{{ $question->id }}"
               data-tick-question aria-label="Tick question #{{ $question->id }}"
               class="mt-1 shrink-0 rounded border-slate-300">

        <span class="mt-0.5 w-6 shrink-0 text-sm font-semibold text-slate-400">{{ $loop->iteration }}.</span>

        <div class="min-w-0 flex-1">
            <p class="text-sm font-medium text-slate-900">{{ Str::limit($question->body, 200) }}</p>

            <div class="mt-1.5 flex flex-wrap items-center gap-2 text-xs">
                <span @class([
                    'rounded px-2 py-0.5 font-medium',
                    'bg-emerald-100 text-emerald-800' => $isLive,
                    'bg-amber-100 text-amber-800' => $isDraft,
                    'bg-slate-200 text-slate-700' => ! $isLive && ! $isDraft,
                ])>{{ $isLive ? 'Published' : $question->status->label() }}</span>

                <span @class([
                    'rounded px-2 py-0.5 font-medium',
                    'bg-emerald-100 text-emerald-800' => $isVerified,
                    'bg-slate-100 text-slate-600' => ! $isVerified,
                ]) @if ($isVerified && $question->verifier) title="Verified by {{ $question->verifier->name }}" @endif>
                    {{ $isVerified ? '✓ Verified' : 'Not verified' }}
                </span>

                <span class="text-slate-500">
                    #{{ $question->id }} ·
                    {{ $question->type->label() }} ·
                    {{ $question->grade_id ? 'Class ' . $question->grade->number : 'Any class' }} ·
                    {{ $question->subject?->translate('name') ?? '—' }}
                </span>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                @can('publish', $question)
                    <button form="review-{{ $question->id }}" name="action"
                            value="{{ $isLive ? 'unpublish' : 'publish' }}"
                            class="{{ $button }} {{ $isLive ? $plain : 'border-emerald-700 bg-emerald-700 text-white hover:bg-emerald-800' }}">
                        {{ $isLive ? 'Unpublish' : 'Publish' }}
                    </button>
                @endcan
                @can('verify', $question)
                    <button form="review-{{ $question->id }}" name="action"
                            value="{{ $isVerified ? 'unverify' : 'verify' }}"
                            class="{{ $button }} {{ $isVerified ? $plain : 'border-emerald-600 bg-white text-emerald-800 hover:bg-emerald-50' }}">
                        {{ $isVerified ? 'Unverify' : 'Verify' }}
                    </button>
                @endcan
                <a href="{{ route('admin.questions.edit', ['question' => $question, 'group' => $record->id]) }}"
                   class="{{ $button }} {{ $plain }}">Edit</a>

                {{-- Where students meet it: only here, or here and in the general feed. --}}
                <button form="general-{{ $question->id }}" type="submit"
                        title="{{ $question->is_general ? 'Click to show it only inside this group' : 'Click to also serve it in the general feed' }}"
                        class="{{ $button }} {{ $question->is_general ? 'border-sky-200 bg-sky-50 text-sky-800 hover:bg-sky-100' : 'border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100' }}">
                    {{ $question->is_general ? 'Group + feed' : 'This group only' }}
                </button>

                <button form="detach-{{ $question->id }}" type="submit"
                        class="px-1 text-xs font-medium text-rose-600 underline hover:text-rose-800">
                    Remove from group
                </button>
            </div>

            <details class="group mt-3">
                <summary class="inline-flex cursor-pointer list-none items-center gap-1 text-xs font-medium text-slate-700 hover:text-slate-900 [&::-webkit-details-marker]:hidden">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="size-4 transition-transform group-open:rotate-90" aria-hidden="true">
                        <path fill-rule="evenodd" d="M7.2 5.2a.75.75 0 0 1 1.1 0l4.2 4.3a.75.75 0 0 1 0 1l-4.2 4.3a.75.75 0 1 1-1.1-1L10.9 10 7.2 6.3a.75.75 0 0 1 0-1.1Z" clip-rule="evenodd"/>
                    </svg>
                    View question and answer
                </summary>
                <div class="mt-2 rounded border border-slate-200 bg-slate-50 p-4">
                    @include('admin.questions.partials.details')
                </div>
            </details>
        </div>

        <label class="shrink-0 text-right text-xs text-slate-500">
            Order
            <input type="number" form="reorder-questions"
                   name="order[{{ $question->id }}]"
                   value="{{ $question->pivot->order }}"
                   min="0" max="999"
                   class="mt-1 block w-16 rounded border border-slate-300 bg-white px-2 py-1 text-sm text-slate-800">
        </label>
    </div>
</li>
