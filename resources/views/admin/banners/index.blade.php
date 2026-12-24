@extends('admin.layout')

@section('title', 'Banners')
@section('heading', 'Home banners')
@section('subheading', 'The promotional cards at the top of the student home screen. Shown in order, lowest number first.')

@section('actions')
    @can('manage-records', App\Models\Banner::class)
        <a href="{{ route('admin.banners.create') }}"
           class="btn btn-primary">
            Add banner
        </a>
    @endcan
@endsection

@section('content')
    <x-admin.table
        :records="$records"
        route-name="admin.banners"
        :model="App\Models\Banner::class"
        :columns="[
            'Order' => fn ($r) => $r->order,
            'Title' => fn ($r) => $r->translate('title'),
            'Tag' => fn ($r) => $r->translate('tag') ?: '—',
            'Links to' => fn ($r) => App\Support\BannerLink::label($r->link_url),
            'Runs' => fn ($r) => trim(
                ($r->starts_at?->format('d M Y') ?? 'now') . ' → ' . ($r->ends_at?->format('d M Y') ?? 'no end')
            ),
            'On air' => fn ($r) => $r->isLive() ? 'Yes' : ($r->is_active ? 'Scheduled / expired' : 'Off'),
        ]" />
@endsection
