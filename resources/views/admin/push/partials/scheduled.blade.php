{{-- What is waiting for its time. Rows, not a table: three buttons do not fit one on a phone. --}}
<div class="bg-white border border-slate-200 rounded shadow-sm">
    <h2 class="px-5 pt-5 font-medium text-slate-900">Waiting to go out</h2>
    @if ($scheduled->isEmpty())
        <p class="px-5 py-4 text-sm text-slate-500">Nothing scheduled.</p>
    @else
        <ul class="mt-3 divide-y divide-slate-100 border-t border-slate-100 text-sm">
            @foreach ($scheduled as $broadcast)
                <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:justify-between">
                    <div class="min-w-0">
                        <p class="font-medium text-slate-900">{{ $broadcast->title['en'] ?? $broadcast->title['ml'] ?? '' }}</p>
                        <p class="text-slate-500">{{ \Illuminate\Support\Str::limit($broadcast->body['en'] ?? $broadcast->body['ml'] ?? '', 90) }}</p>
                        <p class="mt-1 text-slate-700">
                            {{ $broadcast->scheduled_at?->format('D j M Y, g:i a') }}@if ($broadcast->repeat) · {{ $broadcast->repeat->label() }}@if ($broadcast->repeat_until), until {{ $broadcast->repeat_until->format('j M Y') }}@endif
                            @endif
                        </p>
                        <p class="mt-1 text-xs text-slate-500">
                            To: {{ $broadcast->audienceLabel() }} · Opens: {{ $broadcast->destinationLabel() }}@if ($broadcast->sender) · By {{ $broadcast->sender->name }}@endif
                        </p>
                    </div>
                    <div class="flex shrink-0 items-start gap-2">
                        <form method="POST" action="{{ route('admin.push.send-now', $broadcast) }}"
                              onsubmit="if (!confirm('{{ $broadcast->repeat ? 'Send this now? It cannot be called back. It still goes out at its usual times.' : 'Send this now? It cannot be called back, and it will not go out again at its time.' }}')) return false; this.querySelector('button').disabled = true;">
                            @csrf
                            <button type="submit" class="rounded bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-700">Send now</button>
                        </form>
                        <a href="{{ route('admin.push.index', ['tab' => 'scheduled', 'edit' => $broadcast->id]) }}"
                           class="rounded border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50">Edit</a>
                        <form method="POST" action="{{ route('admin.push.cancel', $broadcast) }}"
                              onsubmit="return confirm('{{ $broadcast->repeat ? 'Cancel this and every later one?' : 'Cancel this notification?' }}')">
                            @csrf
                            <button type="submit" class="rounded border border-rose-300 px-3 py-1.5 text-rose-700 hover:bg-rose-50">Cancel</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
