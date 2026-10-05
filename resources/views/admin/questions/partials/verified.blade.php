{{-- Under the status chip: who checked this question, and when. Rendered here
     and by QuestionController::verify(), so the repainted row is the same
     markup as the page load. --}}
<div data-verified-line class="mt-1 text-xs leading-snug">
    @if ($question->verified_at)
        <span class="font-medium text-emerald-700">✓ Verified</span>
        {{-- Stored in UTC like every timestamp; shown in IST, labelled, because
             the people reading it are in Kerala and 04:40 for a 10:10 tick
             reads as a bug. --}}
        @php $at = $question->verified_at->copy()->setTimezone('Asia/Kolkata'); @endphp
        <span class="block text-slate-500" title="{{ $at->toDayDateTimeString() }} IST">
            {{ $at->format('d M Y, h:i A') }} IST
        </span>
        @if ($question->verifier)
            <span class="block max-w-40 truncate text-slate-500">{{ $question->verifier->name }}</span>
        @endif
    @else
        <span class="text-slate-400">Not verified</span>
    @endif
</div>
