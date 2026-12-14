{{-- One ticket status as a coloured pill. --}}
@php
    $colour = match ($status) {
        \App\Enums\SupportTicketStatus::New => 'bg-rose-100 text-rose-800',
        \App\Enums\SupportTicketStatus::InProgress => 'bg-amber-100 text-amber-800',
        \App\Enums\SupportTicketStatus::Resolved => 'bg-emerald-100 text-emerald-800',
        \App\Enums\SupportTicketStatus::Closed => 'bg-slate-200 text-slate-700',
    };
@endphp
<span class="inline-block whitespace-nowrap rounded px-1.5 py-0.5 text-xs font-medium {{ $colour }}">{{ $status->label() }}</span>
