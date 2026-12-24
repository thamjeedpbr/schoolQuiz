{{--
    The answer half of a question: options for the choice types, pairs and
    blanks for the rest, and the script that shows only the one in use.
    Shared by the single form and the bulk-add screen, so both draw - and
    post - exactly the same fields.

    Expects \$question (options and payload are read from it).
--}}
        {{-- Options: MCQ, true/false, image identification --}}
        <div data-for-type="mcq true_false image_identify"
             class="card p-5 space-y-4">
            <div>
                <h2 class="font-medium text-slate-900">Answer options</h2>
                <p class="text-xs text-slate-500">
                    Tick every correct option — more than one is allowed. Two to six
                    options; leave the rest blank.
                </p>
            </div>

            @php $options = old('options', $question->options?->toArray() ?? []); @endphp

            <div class="space-y-2">
                @for ($i = 0; $i < 6; $i++)
                    @php $option = $options[$i] ?? null; @endphp
                    {{-- True/false is exactly two, so rows 3-6 are hidden for it. --}}
                    <div @if ($i >= 2) data-not-for-type="true_false" @endif
                         class="flex items-start gap-3">
                        <label class="flex items-center gap-2 pt-2 shrink-0">
                            <input type="hidden" name="options[{{ $i }}][is_correct]" value="0">
                            <input type="checkbox" name="options[{{ $i }}][is_correct]" value="1"
                                   @checked((bool) ($option['is_correct'] ?? false))
                                   class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-400">
                            <span class="text-xs text-slate-500">correct</span>
                        </label>
                        <input type="text" name="options[{{ $i }}][body]"
                               value="{{ $option['body'] ?? '' }}"
                               placeholder="Option {{ $i + 1 }}" aria-label="Option {{ $i + 1 }}"
                               class="flex-1 rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-brand-200">
                        <input type="hidden" name="options[{{ $i }}][order]" value="{{ $i }}">
                    </div>
                @endfor
            </div>

            @error('options')
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Payload: match pairs and fill-in-the-blank answers --}}
        <div data-for-type="match fill_blank"
             class="card p-5 space-y-4">
            <div>
                <h2 class="font-medium text-slate-900" data-for-type="match">Match pairs</h2>
                <h2 class="font-medium text-slate-900" data-for-type="fill_blank">Blanks</h2>
                <p class="text-xs text-slate-500" data-for-type="match">
                    Each pair is one row. At least two.
                </p>
                <p class="text-xs text-slate-500" data-for-type="fill_blank">
                    Write the blank in the question text as ______ (six underscores).
                </p>
            </div>

            @php $payload = old('payload', $question->payload ?? []); @endphp

            <div data-for-type="match">
                <div class="mt-1 space-y-2">
                    @for ($i = 0; $i < 5; $i++)
                        <div class="grid gap-2 sm:grid-cols-2">
                            <input type="text" name="payload[pairs][{{ $i }}][left]"
                                   value="{{ $payload['pairs'][$i]['left'] ?? '' }}"
                                   placeholder="Left {{ $i + 1 }}" aria-label="Left {{ $i + 1 }}"
                                   class="rounded border border-slate-300 px-3 py-2 text-sm">
                            <input type="text" name="payload[pairs][{{ $i }}][right]"
                                   value="{{ $payload['pairs'][$i]['right'] ?? '' }}"
                                   placeholder="Right {{ $i + 1 }}" aria-label="Right {{ $i + 1 }}"
                                   class="rounded border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    @endfor
                </div>
            </div>

            <div data-for-type="fill_blank">
                <p class="text-xs text-slate-500">
                    One row per blank. Separate alternative spellings with a comma — any of
                    them counts as correct.
                </p>
                <div class="mt-1 space-y-2">
                    @for ($i = 0; $i < 3; $i++)
                        @php
                            $accepted = $payload['blanks'][$i]['accepted'] ?? [];
                            $accepted = is_array($accepted) ? implode(', ', $accepted) : $accepted;
                        @endphp
                        <div class="flex gap-2">
                            <input type="number" name="payload[blanks][{{ $i }}][position]"
                                   value="{{ $payload['blanks'][$i]['position'] ?? $i + 1 }}"
                                   class="w-20 rounded border border-slate-300 px-3 py-2 text-sm" placeholder="#" aria-label="Blank {{ $i + 1 }} position">
                            <input type="text" name="payload[blanks][{{ $i }}][accepted]"
                                   value="{{ $accepted }}"
                                   placeholder="Accepted answers, comma separated" aria-label="Blank {{ $i + 1 }} accepted answers"
                                   class="flex-1 rounded border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    @endfor
                </div>
            </div>

            @error('payload')
                <p class="text-xs text-rose-600">{{ $message }}</p>
            @enderror
        </div>

    {{--
        Show only the answer fields the chosen type actually uses.

        A match question has no options and an MCQ has no blanks, so showing all
        of them at once meant every editor scrolled past two thirds of the form
        that did not apply - and, worse, invited somebody to fill in a section
        that would be silently thrown away on save.

        Progressive enhancement on purpose: with no JavaScript every section is
        visible, which is exactly how this screen behaved before. Nothing is
        disabled, only hidden - the empty inputs still post and are dropped
        server-side as they always were, so the type is decided by the `type`
        column and never by which fields happened to be on screen.
    --}}
    {{--
        The `hidden` attribute comes from the UA stylesheet, so any element also
        carrying a Tailwind display class - `flex` on the option rows, `grid` on
        the match pairs - would out-specify it and stay visible. This is what
        makes the attribute actually mean hidden here.
    --}}
    <style>[hidden] { display: none !important; }</style>

    <script>
        (function () {
            // A select on the single form, a row of radio buttons on bulk add.
            const typeInputs = document.querySelectorAll('[name="type"]');
            if (!typeInputs.length) return;

            function current() {
                const el = document.querySelector('select[name="type"], [name="type"]:checked');
                return el ? el.value : '';
            }

            const shown = document.querySelectorAll('[data-for-type]');
            const hidden = document.querySelectorAll('[data-not-for-type]');

            function apply() {
                const type = current();

                shown.forEach(function (el) {
                    const types = el.dataset.forType.split(' ');
                    el.hidden = !types.includes(type);
                });

                hidden.forEach(function (el) {
                    const types = el.dataset.notForType.split(' ');
                    el.hidden = types.includes(type);
                });
            }

            typeInputs.forEach(function (el) { el.addEventListener('change', apply); });
            apply();
        })();
    </script>
