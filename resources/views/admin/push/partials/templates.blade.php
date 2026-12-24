{{-- Saved messages, by the moment they are for. "Use" opens the form filled in. --}}
<div class="flex flex-wrap items-center justify-between gap-3">
    <p class="text-sm text-slate-500">Ready-made messages. Using one fills in the form, and nothing is sent until you press Send.</p>
    <a href="{{ route('admin.push.templates.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">New template</a>
</div>

@forelse ($templates->groupBy(fn ($t) => $t->moment->label()) as $moment => $group)
    <x-admin.panel :title="$moment">
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($group as $template)
                <li class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:justify-between">
                    <div @class(['min-w-0 space-y-2', 'opacity-50' => ! $template->is_active])>
                        @foreach (['ml', 'en'] as $language)
                            @if (isset($template->title[$language]) || isset($template->body[$language]))
                                <div lang="{{ $language }}">
                                    <p class="font-medium text-slate-900">{{ $template->title[$language] ?? '' }}</p>
                                    <p class="text-slate-600">{{ $template->body[$language] ?? '' }}</p>
                                </div>
                            @endif
                        @endforeach
                        <p class="text-xs text-slate-500">Opens: {{ $template->destination->label() }}</p>
                    </div>
                    <div class="flex shrink-0 flex-wrap items-start gap-2">
                        @if ($template->is_active)
                            <a href="{{ route('admin.push.index', ['tab' => 'send', 'template' => $template->id]) }}"
                               class="rounded bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">Use</a>
                            <a href="{{ route('admin.push.index', ['tab' => 'scheduled', 'template' => $template->id]) }}#compose"
                               class="rounded border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">Schedule</a>
                        @endif
                        <a href="{{ route('admin.push.templates.edit', $template) }}"
                           class="rounded border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">Edit</a>
                        <form method="POST" action="{{ route('admin.push.templates.toggle', $template) }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="is_active" value="{{ $template->is_active ? 0 : 1 }}">
                            <button type="submit" class="rounded border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">
                                {{ $template->is_active ? 'Switch off' : 'Switch on' }}
                            </button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    </x-admin.panel>
@empty
    <p class="rounded border border-slate-200 bg-white px-5 py-4 text-sm text-slate-500 shadow-sm">No templates yet.</p>
@endforelse
