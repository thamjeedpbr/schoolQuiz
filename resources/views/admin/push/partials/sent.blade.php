{{-- What went out, was cancelled or was skipped, newest first. --}}
<div class="bg-white border border-slate-200 rounded shadow-sm">
    <h2 class="px-5 pt-5 font-medium text-slate-900">Sent</h2>
    @if ($broadcasts->isEmpty())
        <p class="px-5 py-4 text-sm text-slate-500">Nothing sent yet.</p>
    @else
        <ul class="mt-3 divide-y divide-slate-100 border-t border-slate-100 text-sm">
            @foreach ($broadcasts as $broadcast)
                <li class="flex flex-col gap-2 px-5 py-4 sm:flex-row sm:justify-between sm:gap-6">
                    <div class="min-w-0">
                        <p class="font-medium text-slate-900">{{ $broadcast->title['en'] ?? $broadcast->title['ml'] ?? '' }}</p>
                        <p class="text-slate-500">{{ \Illuminate\Support\Str::limit($broadcast->body['en'] ?? $broadcast->body['ml'] ?? '', 90) }}</p>
                        @if ($broadcast->note)
                            <p class="mt-1 text-xs text-amber-700">{{ $broadcast->note }}</p>
                        @endif
                        <p class="mt-1 text-xs text-slate-500">
                            {{ ($broadcast->scheduled_at ?? $broadcast->created_at)?->format('j M Y, g:i a') }} ·
                            To: {{ $broadcast->audienceLabel() }} · Opens: {{ $broadcast->destinationLabel() }}@if ($broadcast->sender) · By {{ $broadcast->sender->name }}@endif
                        </p>
                    </div>
                    <div class="shrink-0 text-slate-700 sm:text-right">
                        @if ($broadcast->status === \App\Models\PushBroadcast::SENT)
                            <p>{{ number_format($broadcast->accounts) }} {{ str('family')->plural($broadcast->accounts) }}</p>
                            <p class="text-xs text-slate-500">{{ number_format($broadcast->delivered) }} of {{ number_format($broadcast->devices) }} phones and browsers</p>
                            @if ($broadcast->failed > 0)
                                <p class="text-xs text-rose-600">{{ number_format($broadcast->failed) }} failed</p>
                            @endif
                        @else
                            <p class="text-amber-700">{{ str($broadcast->status)->title() }}</p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($broadcasts->hasPages())
            <div class="border-t border-slate-100 px-5 py-3">{{ $broadcasts->links() }}</div>
        @endif
    @endif
</div>
