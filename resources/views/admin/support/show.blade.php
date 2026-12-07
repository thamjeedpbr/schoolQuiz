@extends('admin.layout')

@section('title', "Help desk #{$ticket->id}")
@section('heading', "Help desk #{$ticket->id} · {$ticket->category->label()}")

@section('actions')
    <a href="{{ route('admin.support.index') }}" class="text-sm text-slate-600 hover:underline">&larr; Help desk</a>
@endsection

@section('content')
    <div class="grid gap-4 lg:grid-cols-3">
        {{-- The conversation --}}
        <div class="space-y-4 lg:col-span-2">
            <div class="bg-white border border-slate-200 rounded shadow-sm p-4 space-y-3">
                @foreach ($ticket->messages as $message)
                    @php $fromAdmin = $message->sender === \App\Enums\SupportSender::Admin; @endphp
                    <div class="flex {{ $fromAdmin ? 'justify-end' : 'justify-start' }}">
                        <div class="max-w-[85%] rounded-lg px-3 py-2 {{ $fromAdmin ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-800' }}">
                            <p class="text-xs {{ $fromAdmin ? 'text-slate-300' : 'text-slate-500' }}">
                                {{ $fromAdmin ? ($message->author?->name ?? 'Admin') : ($ticket->student?->name ?? 'Student') }}
                                · {{ $message->created_at->format('d M Y, H:i') }}
                            </p>
                            @if (filled($message->body))
                                <p class="mt-1 whitespace-pre-line text-sm">{{ $message->body }}</p>
                            @endif
                            @php $attachments = $message->attachmentUrls(); @endphp
                            @if ($attachments !== [])
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($attachments as $file)
                                        <a href="{{ $file['url'] }}" target="_blank" rel="noopener" title="Open full size">
                                            <img src="{{ $file['url'] }}" alt="{{ $file['name'] }}"
                                                 class="h-32 w-auto rounded border border-slate-300 bg-white object-contain">
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            <form method="POST" action="{{ route('admin.support.reply', $ticket) }}" enctype="multipart/form-data"
                  class="bg-white border border-slate-200 rounded shadow-sm p-4 space-y-3">
                @csrf
                <x-admin.field name="message" label="Reply to the student" type="textarea" :rows="4"
                               help="The family gets a notification in the app. A new ticket moves to In progress." />
                <div>
                    <label for="attachments" class="block text-sm font-medium text-slate-700">Images (optional)</label>
                    <input type="file" id="attachments" name="attachments[]" multiple accept="image/jpeg,image/png,image/webp"
                           class="mt-1 block text-sm">
                    <p class="mt-1 text-xs text-slate-500">Up to {{ config('quiz.support.max_attachments') }} pictures, JPEG, PNG or WebP.</p>
                </div>
                <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">Send reply</button>
            </form>
        </div>

        {{-- Who and what --}}
        <div class="space-y-4">
            <form method="POST" action="{{ route('admin.support.status', $ticket) }}"
                  class="bg-white border border-slate-200 rounded shadow-sm p-4 space-y-3">
                @csrf
                @method('PATCH')
                <div class="flex items-center justify-between">
                    <h2 class="font-medium text-slate-900">Status</h2>
                    @include('admin.support.partials.status', ['status' => $ticket->status])
                </div>
                <x-admin.field name="status" label="Change to" type="select" required :options="$statuses" :value="$ticket->status->value" />
                <p class="text-xs text-slate-500">Resolved or Closed notifies the family. A student writing on a resolved conversation reopens it; a closed one cannot be written on.</p>
                <button type="submit" class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Update status</button>
            </form>

            <div class="bg-white border border-slate-200 rounded shadow-sm p-4 text-sm">
                <h2 class="font-medium text-slate-900">Student</h2>
                <dl class="mt-2 grid grid-cols-3 gap-x-2 gap-y-1">
                    <dt class="text-slate-500">Name</dt>
                    <dd class="col-span-2">
                        @if ($ticket->student)
                            <a href="{{ route('admin.users.show', $ticket->student) }}" class="underline">{{ $ticket->student->name }}</a>
                        @else
                            Deleted student
                        @endif
                    </dd>
                    <dt class="text-slate-500">Class</dt>
                    <dd class="col-span-2">{{ $ticket->grade ? 'Class '.$ticket->grade->number : '—' }} <span class="text-xs text-slate-400">(when reported)</span></dd>
                    <dt class="text-slate-500">XP level</dt>
                    <dd class="col-span-2">{{ $ticket->student_level ?? '—' }}</dd>
                    <dt class="text-slate-500">School</dt>
                    <dd class="col-span-2">{{ $ticket->student?->school?->name_en ?? '—' }}</dd>
                    <dt class="text-slate-500">Account</dt>
                    <dd class="col-span-2 break-all">{{ collect([$ticket->account?->name, $ticket->account?->phone, $ticket->account?->email])->filter()->implode(' · ') ?: '—' }}</dd>
                    <dt class="text-slate-500">Opened</dt>
                    <dd class="col-span-2">{{ $ticket->created_at->format('d M Y, H:i') }}</dd>
                </dl>
            </div>

            <div class="bg-white border border-slate-200 rounded shadow-sm p-4 text-sm">
                <h2 class="font-medium text-slate-900">Question</h2>
                @if ($ticket->question_id)
                    <dl class="mt-2 grid grid-cols-3 gap-x-2 gap-y-1">
                        <dt class="text-slate-500">ID</dt>
                        <dd class="col-span-2">#{{ $ticket->question_id }}
                            @if ($ticket->question)
                                · <a href="{{ route('admin.questions.edit', $ticket->question) }}" class="underline">Edit question</a>
                            @else
                                <span class="text-slate-400">(deleted)</span>
                            @endif
                        </dd>
                        <dt class="text-slate-500">Subject</dt>
                        <dd class="col-span-2">{{ $ticket->subject?->translate('name') ?? '—' }}</dd>
                        <dt class="text-slate-500">Pinned level</dt>
                        <dd class="col-span-2">{{ $ticket->level ? 'Level '.$ticket->level->level_number : 'Any level' }}</dd>
                    </dl>
                    @if ($ticket->question)
                        <p class="mt-3 whitespace-pre-line rounded bg-slate-50 p-2 text-slate-700">{{ $ticket->question->body }}</p>
                    @endif

                    @if ($sameQuestion->isNotEmpty())
                        <div class="mt-3 rounded border border-amber-200 bg-amber-50 p-2">
                            <p class="text-xs font-medium text-amber-900">{{ $sameQuestion->count() }} other report(s) on this question</p>
                            <ul class="mt-1 space-y-0.5 text-xs">
                                @foreach ($sameQuestion as $other)
                                    <li>
                                        <a href="{{ route('admin.support.show', $other) }}" class="underline">#{{ $other->id }}</a>
                                        {{ $other->student?->name }} ·
                                        @include('admin.support.partials.status', ['status' => $other->status])
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @else
                    <p class="mt-2 text-slate-500">Not about a particular question.{{ $ticket->subject ? ' Subject: '.$ticket->subject->translate('name') : '' }}</p>
                @endif
            </div>
        </div>
    </div>
@endsection
