{{-- What is waiting for its time. --}}
<div class="bg-white border border-slate-200 rounded shadow-sm">
    <h2 class="px-5 pt-5 font-medium text-slate-900">Scheduled</h2>
    @error('broadcast')
        <p class="px-5 pt-2 text-sm text-rose-600">{{ $message }}</p>
    @enderror
    @if ($scheduled->isEmpty())
        <p class="px-5 py-4 text-sm text-slate-500">Nothing scheduled.</p>
    @else
        <table class="mt-3 w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-5 py-2">Notification</th>
                    <th class="px-3 py-2">To</th>
                    <th class="px-3 py-2">Goes out</th>
                    <th class="px-5 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($scheduled as $broadcast)
                    <tr class="align-top">
                        <td class="px-5 py-3">
                            <div class="font-medium text-slate-900">{{ $broadcast->title['en'] ?? $broadcast->title['ml'] ?? '' }}</div>
                            <div class="text-slate-500">{{ \Illuminate\Support\Str::limit($broadcast->body['en'] ?? $broadcast->body['ml'] ?? '', 90) }}</div>
                            <div class="mt-1 text-xs text-slate-400">Opens: {{ $broadcast->destinationLabel() }}</div>
                        </td>
                        <td class="px-3 py-3 text-slate-700">{{ $broadcast->audienceLabel() }}</td>
                        <td class="px-3 py-3 text-slate-700">
                            {{ $broadcast->scheduled_at?->format('D j M Y, g:i a') }}
                            @if ($broadcast->repeat)
                                <div class="text-xs text-slate-500">
                                    {{ $broadcast->repeat->label() }}@if ($broadcast->repeat_until), until {{ $broadcast->repeat_until->format('j M Y') }}@endif
                                </div>
                            @endif
                            <div class="text-xs text-slate-400">{{ $broadcast->sender?->name }}</div>
                        </td>
                        <td class="px-5 py-3">
                            <div class="flex justify-end gap-3">
                                <a href="{{ route('admin.push.index', ['edit' => $broadcast->id]) }}#compose" class="text-slate-700 underline">Edit</a>
                                <form method="POST" action="{{ route('admin.push.cancel', $broadcast) }}"
                                      onsubmit="return confirm('{{ $broadcast->repeat ? 'Cancel this and every later one?' : 'Cancel this notification?' }}')">
                                    @csrf
                                    <button type="submit" class="text-rose-700 underline">Cancel</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
