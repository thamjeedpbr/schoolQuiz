@extends('admin.layout')

@section('title', 'Push notifications')
@section('heading', 'Push notifications')
@section('subheading', 'Messages to families’ Android phones and browsers. Each one also lands in the app’s notification list.')

@section('content')
    <div class="max-w-3xl space-y-5">
        <x-admin.tabs label="Push notifications" :current="$tab" :tabs="collect($tabs)->map(fn ($text, $key) => [
            'label' => $text,
            'url' => route('admin.push.index', ['tab' => $key]),
            'count' => $key === 'scheduled' ? $scheduledCount : 0,
        ])->all()" />

        @if (! $connected && $tab !== 'connection')
            <p class="rounded border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
                Firebase is not connected, so messages reach only the list inside the app and no phone shows them.
                <a href="{{ route('admin.push.index', ['tab' => 'connection']) }}" class="underline">Connect it</a>
            </p>
        @endif

        @switch($tab)
            @case('scheduled')
                @if ($editing)
                    @include('admin.push.partials.compose', ['when' => 'later'])
                    @include('admin.push.partials.scheduled')
                @else
                    @include('admin.push.partials.scheduled')
                    @include('admin.push.partials.compose', ['when' => 'later'])
                @endif
                @break
            @case('reminder')
                @include('admin.push.partials.reminder')
                @break
            @case('templates')
                @include('admin.push.partials.templates')
                @break
            @case('sent')
                @include('admin.push.partials.sent')
                @break
            @case('connection')
                @include('admin.push.partials.connection')
                @break
            @default
                @include('admin.push.partials.compose', ['when' => 'now'])
        @endswitch
    </div>
@endsection
