{{-- One coloured chip for an AI batch status, used by every AI screen. --}}
@props(['status'])

@php use App\Enums\AiBatchStatus; @endphp

<span @class([
    'inline-block rounded-full px-2 py-0.5 text-xs font-medium',
    'bg-sky-100 text-sky-800' => $status->isRunning(),
    'bg-emerald-100 text-emerald-800' => $status === AiBatchStatus::Ready || $status === AiBatchStatus::Confirmed,
    'bg-amber-100 text-amber-800' => $status === AiBatchStatus::PartiallyFailed,
    'bg-rose-100 text-rose-800' => $status === AiBatchStatus::Failed,
    'bg-slate-100 text-slate-600' => $status === AiBatchStatus::Discarded,
])>
    {{ $status->label() }}
</span>
