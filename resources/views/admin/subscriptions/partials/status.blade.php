{{-- A subscription's status as it is NOW. The date decides, not the stored
     status: until the nightly sweep runs, an ended trial still says "trialing". --}}
@if ($subscription)
    <span @class([
        'rounded-full px-2 py-0.5 text-xs font-medium',
        'bg-emerald-100 text-emerald-800' => $subscription->isEntitled(),
        'bg-rose-100 text-rose-800' => ! $subscription->isEntitled(),
    ])>{{ $subscription->isEntitled() || ! $subscription->status->grantsAccess() ? $subscription->status->label() : 'Expired' }}</span>
@else
    <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">No subscription</span>
@endif
