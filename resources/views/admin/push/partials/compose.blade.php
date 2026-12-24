{{--
    Write a notification: what it says, what a tap opens and who gets it. $when is
    'now' on the Send now tab and 'later' on the Scheduled one, which adds a time.
--}}
@php
    $group = \App\Enums\PushDestination::QuestionGroup->value;
    $destination = old('destination', $editing?->destination->value ?? $template?->destination->value ?? 'notifications');
    $audience = old('audience', $editing?->user_id !== null ? 'account' : 'everyone');
    $later = $when === 'later';
    $filled = $editing ?? $template;
@endphp
<form method="POST" id="compose"
      action="{{ $editing ? route('admin.push.update', $editing) : route('admin.push.send') }}"
      class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
    @csrf
    @if ($editing) @method('PUT') @endif
    <input type="hidden" name="when" value="{{ $when }}">
    <h2 class="font-medium text-slate-900">{{ $editing ? 'Change a scheduled notification' : ($later ? 'Schedule a notification' : 'Send a notification now') }}</h2>
    <p class="text-sm text-slate-500">
        Write it in one language or both. Each phone gets the language its app is set to, and the other one
        when that is left blank. It also appears in the app's notification inbox.
    </p>

    @if ($templates->isNotEmpty())
        <div>
            <label for="template" class="block text-sm font-medium text-slate-700">Start from a template</label>
            <select id="template" class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
                <option value="">Write my own</option>
                @foreach ($templates->groupBy(fn ($t) => $t->moment->label()) as $moment => $ready)
                    <optgroup label="{{ $moment }}">
                        @foreach ($ready as $option)
                            <option value="{{ $option->id }}" @selected($option->id === $template?->id)
                                    data-fields="{{ json_encode($option->fields(), JSON_UNESCAPED_UNICODE) }}">{{ $option->title['ml'] ?? $option->title['en'] ?? '' }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-slate-500">Fills in the words and the screen below. Change anything you like: the template stays as it is.</p>
        </div>
    @endif

    <div class="grid gap-4 sm:grid-cols-2">
        <x-admin.field name="title_en" label="Title (English)" :value="$filled?->title['en'] ?? ''" help="Up to {{ $titleMax }} characters." />
        <x-admin.field name="title_ml" label="Title (Malayalam)" :value="$filled?->title['ml'] ?? ''" />
        <x-admin.field name="body_en" type="textarea" :rows="3" label="Message (English)" :value="$filled?->body['en'] ?? ''" help="Up to {{ $bodyMax }} characters." />
        <x-admin.field name="body_ml" type="textarea" :rows="3" label="Message (Malayalam)" :value="$filled?->body['ml'] ?? ''" />
    </div>

    <fieldset class="space-y-3 border-t border-slate-100 pt-4">
        <legend class="text-sm font-medium text-slate-700">When tapped, open</legend>
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="destination" class="block text-sm font-medium text-slate-700">Screen</label>
                <select id="destination" name="destination"
                        class="mt-1 block w-full rounded border border-slate-300 px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400">
                    @foreach ($destinations as $heading => $options)
                        <optgroup label="{{ $heading }}">
                            @foreach ($options as $value => $label)
                                <option value="{{ $value }}" @selected($destination === $value)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('destination')
                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                @enderror
            </div>
            <div data-show-when="destination" data-show-value="{{ $group }}">
                <x-admin.field name="question_group_id" type="select" label="Question group" :options="$questionGroups"
                               :value="$editing?->destination_id" placeholder="Choose a group"
                               help="Sent only to families with a child who can open it: its exam category, its medium, its class or above." />
            </div>
        </div>
        <p class="text-xs text-slate-500">
            App versions from before this was added open the notifications page instead. The website has no help desk page, so there
            that one does too.
        </p>
    </fieldset>

    <fieldset class="space-y-3 border-t border-slate-100 pt-4">
        <legend class="text-sm font-medium text-slate-700">Send to</legend>
        <label class="flex items-center gap-2 text-sm text-slate-700">
            <input type="radio" name="audience" value="everyone" @checked($audience === 'everyone')>
            Families - every account with a child, narrowed below if you like
        </label>
        <div class="space-y-1 pl-6" data-show-when="audience" data-show-value="everyone">
            <div class="grid gap-4 sm:grid-cols-3">
                <x-admin.field name="grade_id" type="select" label="Class" :options="$grades" :value="$editing?->grade_id" placeholder="Every class" />
                <x-admin.field name="medium" type="select" label="Medium" :options="$mediums" :value="$editing?->medium?->value" placeholder="Both mediums" />
                <x-admin.field name="plan_audience" type="select" label="Plan" :options="$planAudiences" :value="$editing?->plan_audience?->value" placeholder="Paid or not" />
            </div>
            <p class="text-xs text-slate-500">Each child has a plan of their own, so a family with one paid child and one unpaid one is in both groups.</p>
        </div>
        <label class="flex items-center gap-2 text-sm text-slate-700">
            <input type="radio" name="audience" value="account" @checked($audience === 'account')>
            One account - useful for a test on your own phone first
        </label>
        <div class="pl-6" data-show-when="audience" data-show-value="account">
            <x-admin.field name="account" label="Email or phone number" :value="$editing?->account->email ?? $editing?->account->phone ?? ''" />
        </div>
        @error('audience')
            <p class="text-xs text-rose-600">{{ $message }}</p>
        @enderror
    </fieldset>

    @if ($later)
        <fieldset class="space-y-3 border-t border-slate-100 pt-4">
            <legend class="text-sm font-medium text-slate-700">When</legend>
            <div class="grid gap-4 sm:grid-cols-3">
                <x-admin.field name="scheduled_at" type="datetime-local" label="Date and time (India)" :value="$editing?->scheduled_at?->format('Y-m-d\TH:i')" />
                <x-admin.field name="repeat" type="select" label="Repeat" :options="$repeats" :value="$editing?->repeat?->value" placeholder="Just once" />
                <div data-show-when="repeat" data-show-value="*">
                    <x-admin.field name="repeat_until" type="date" label="Last day" :value="$editing?->repeat_until?->toDateString()" help="Blank: until you cancel it." />
                </div>
            </div>
        </fieldset>
    @endif

    <div class="flex items-center gap-3">
        <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            {{ $editing ? 'Save changes' : ($later ? 'Schedule' : 'Send now') }}
        </button>
        @if ($editing)
            <a href="{{ route('admin.push.index', ['tab' => 'scheduled']) }}" class="text-sm text-slate-600 underline">Leave it as it was</a>
        @endif
    </div>
</form>

<script>
    // Shows only the fields the choices above call for. Without it, all show.
    (() => {
        const form = document.getElementById('compose');
        const value = (name) => new FormData(form).get(name) ?? '';
        const refresh = () => form.querySelectorAll('[data-show-when]').forEach((el) => {
            const now = value(el.dataset.showWhen);
            el.hidden = el.dataset.showValue === '*' ? now === '' : now !== el.dataset.showValue;
        });

        form.addEventListener('change', refresh);
        form.addEventListener('submit', (event) => {
            if (value('when') === 'now' && !confirm('Send this notification now? It cannot be called back.')) {
                event.preventDefault();
                return;
            }
            // The server refuses a second one too; this only saves the wait.
            form.querySelector('button[type="submit"]').disabled = true;
        });
        // Back to this page with the browser's button: ready to use again.
        window.addEventListener('pageshow', () => { form.querySelector('button[type="submit"]').disabled = false; });

        // A template fills in the words and the screen, asking first if that
        // would replace something typed here.
        const template = document.getElementById('template');
        const words = ['title_en', 'title_ml', 'body_en', 'body_ml'];
        const typed = () => words.map((name) => form.elements[name].value).join('\n');
        let filled = template?.value ? typed() : '\n\n\n';
        let chosen = template?.value;

        template?.addEventListener('change', () => {
            const option = template.selectedOptions[0];
            if (!option.dataset.fields) return;
            if (typed() !== filled && !confirm('Replace what you have written with this template?')) {
                template.value = chosen;
                return;
            }
            Object.entries(JSON.parse(option.dataset.fields)).forEach(([name, text]) => { form.elements[name].value = text; });
            filled = typed();
            chosen = template.value;
            refresh();
        });
        refresh();
    })();
</script>
