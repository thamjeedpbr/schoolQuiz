@extends('admin.layout')

@section('title', 'AI models')
@section('heading', 'AI models')
@section('subheading', 'Which models can generate questions, on whose keys. Keys are stored encrypted and never shown again.')

@section('actions')
    {{-- Reached from the generate screen now, not the sidebar. --}}
    <a href="{{ route('admin.ai.generate') }}" class="text-sm text-slate-600 hover:underline">
        &larr; Generate with AI
    </a>
    <a href="{{ route('admin.ai-models.create') }}"
       class="btn btn-primary">
        Add model
    </a>
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.ai-models"
        :columns="[
            'Name' => fn ($r) => $r->name,
            'Provider' => fn ($r) => $r->provider->label(),
            'Model id' => fn ($r) => $r->model_id,
            'Default' => fn ($r) => $r->is_default ? 'Yes' : '',
            'Last used' => fn ($r) => $r->last_used_at?->diffForHumans() ?? '—',
            'Last error' => fn ($r) => $r->last_error ? str($r->last_error)->limit(60) : '—',
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
