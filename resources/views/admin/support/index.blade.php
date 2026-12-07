@extends('admin.layout')

@section('title', 'Help desk')
@section('heading', 'Help desk')
@section('subheading', 'Doubts, mistakes in questions and technical problems reported by students. Open one to read the screenshots and reply - the family is notified.')

@section('content')
    <div class="grid gap-3 sm:grid-cols-4">
        @foreach (\App\Enums\SupportTicketStatus::cases() as $case)
            <a href="{{ route('admin.support.index', ['status' => $case->value]) }}"
               class="rounded border border-slate-200 bg-white p-3 shadow-sm hover:bg-slate-50">
                <p class="text-xs text-slate-500">{{ $case->label() }}</p>
                <p class="text-xl font-semibold text-slate-900">{{ number_format($counts[$case->value] ?? 0) }}</p>
            </a>
        @endforeach
    </div>

    @if ($mostReported->isNotEmpty())
        <div class="rounded border border-amber-200 bg-amber-50 p-4 text-sm">
            <p class="font-medium text-amber-900">Questions reported by more than one student (still open)</p>
            <ul class="mt-2 space-y-1">
                @foreach ($mostReported as $row)
                    <li class="flex flex-wrap items-baseline gap-2">
                        <span class="rounded bg-amber-200 px-1.5 py-0.5 text-xs font-semibold text-amber-900">{{ $row->reports }} reports</span>
                        <a href="{{ route('admin.support.index', ['question_id' => $row->question_id, 'status' => '']) }}" class="underline">
                            Question #{{ $row->question_id }}
                        </a>
                        <span class="text-amber-900/80">{{ \Illuminate\Support\Str::limit($row->question?->body, 90) }}</span>
                        @if ($row->question)
                            <a href="{{ route('admin.questions.edit', $row->question_id) }}" class="text-xs underline">Edit question</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <x-admin.field name="status" label="Status" type="select" :options="$statuses" :value="$status" placeholder="Any status" />
        <x-admin.field name="category" label="About" type="select" :options="$categories" :value="request('category')" placeholder="Anything" />
        <x-admin.field name="question_id" label="Question ID" type="number" :value="request('question_id')" />
        <x-admin.field name="search" label="Student name" :value="request('search')" />
        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.support.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <p class="text-sm text-slate-500">{{ number_format($tickets->total()) }} conversations</p>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="px-4 py-2.5 font-medium">#</th>
                    <th class="px-4 py-2.5 font-medium">Student</th>
                    <th class="px-4 py-2.5 font-medium">About</th>
                    <th class="px-4 py-2.5 font-medium">Question</th>
                    <th class="px-4 py-2.5 font-medium">Last message</th>
                    <th class="px-4 py-2.5 font-medium">Status</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($tickets as $ticket)
                    <tr class="hover:bg-slate-50 {{ $ticket->unread_by_admin ? 'font-medium' : '' }}">
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            <a href="{{ route('admin.support.show', $ticket) }}" class="text-slate-800 hover:underline">#{{ $ticket->id }}</a>
                            @if ($ticket->unread_by_admin)
                                <span class="ml-1 inline-block size-2 rounded-full bg-rose-500" title="Unread"></span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ $ticket->student?->name ?? 'Deleted student' }}
                            <br><span class="text-xs font-normal text-slate-500">
                                {{ $ticket->grade ? 'Class '.$ticket->grade->number : 'No class' }}
                                @if ($ticket->student_level) · Level {{ $ticket->student_level }} @endif
                            </span>
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ $ticket->category->label() }}
                            @if ($ticket->subject)
                                <br><span class="text-xs font-normal text-slate-500">{{ $ticket->subject->translate('name') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            @if ($ticket->question_id)
                                <a href="{{ route('admin.support.index', ['question_id' => $ticket->question_id, 'status' => '']) }}"
                                   class="hover:underline" title="{{ \Illuminate\Support\Str::limit($ticket->question?->body, 120) }}">#{{ $ticket->question_id }}</a>
                                @if ($ticket->question_reports > 1)
                                    <span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800"
                                          title="Reports from all students on this question">{{ $ticket->question_reports }} reports</span>
                                @endif
                            @else
                                <span class="text-slate-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 min-w-56 max-w-md whitespace-normal">
                            <a href="{{ route('admin.support.show', $ticket) }}" class="text-slate-700 hover:underline">{{ $ticket->last_message_preview }}</a>
                            <br><span class="text-xs font-normal text-slate-500">{{ $ticket->last_message_at?->diffForHumans() }}</span>
                        </td>
                        <td class="px-4 py-2.5">@include('admin.support.partials.status', ['status' => $ticket->status])</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">Nothing here.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $tickets->links() }}
@endsection
