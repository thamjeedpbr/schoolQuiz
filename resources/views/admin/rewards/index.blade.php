@extends('admin.layout')

@section('title', 'Rewards')
@section('heading', 'Rewards')
@section('subheading', 'The daily-login run. Day 1 is a new streak; the cycle wraps once a student passes the last day.')

@section('actions')
    <a href="{{ route('admin.rewards.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add reward
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.rewards"
        :columns="[
            'Type' => fn ($r) => $r->type->label(),
            'Day' => fn ($r) => $r->day_index ?? '—',
            'Name' => fn ($r) => $r->translate('name'),
            'XP' => fn ($r) => $r->payload['xp'] ?? 0,
            'Coins' => fn ($r) => $r->payload['coins'] ?? 0,
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
