@extends('admin.layout')

@section('title', 'Topics')
@section('heading', 'Topics')
@section('subheading', 'Chapters within a subject. Optional on a question, but they drive weak-topic reporting.')

@section('actions')
    @can('manage-records', App\Models\Topic::class)
        <a href="{{ route('admin.topics.create') }}"
           class="btn btn-primary">
            Add topic
        </a>
    @endcan
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.topics"
        :model="App\Models\Topic::class"
        :columns="[
            'Name' => fn ($r) => $r->translate('name'),
            'Subject' => fn ($r) => $r->subject?->translate('name'),
            'Class' => fn ($r) => $r->grade ? 'Class '.$r->grade->number : '—',
            'Active' => fn ($r) => $r->is_active ? 'Yes' : 'No',
        ]" />
@endsection
