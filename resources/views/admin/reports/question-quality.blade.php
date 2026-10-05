@extends('admin.layout')

@section('title', 'Question quality')
@section('heading', 'Question quality')
@section('subheading', 'Questions almost nobody gets right are usually mis-tagged difficulty or a wrong answer key.')

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-3">
        <x-admin.field name="minimum" label="Minimum answers" type="number" :value="$minimum"
                       help="Ignore questions too few students have seen to judge." />
        <div class="flex items-end">
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Show</button>
        </div>
    </form>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-slate-600 text-left">
            <tr>
                <th class="px-4 py-2.5 font-medium">Question</th>
                <th class="px-4 py-2.5 font-medium">Class / Subject</th>
                <th class="px-4 py-2.5 font-medium">Tagged</th>
                <th class="px-4 py-2.5 font-medium text-right">Answers</th>
                <th class="px-4 py-2.5 font-medium text-right">Correct</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse ($questions as $question)
                @php $rate = (float) $question->success_rate; @endphp
                <tr class="hover:bg-slate-50">
                    <td class="px-4 py-2.5 min-w-64 max-w-md whitespace-normal">
                        <a href="{{ route('admin.questions.edit', $question) }}" class="text-slate-800 hover:underline">
                            {{ \Illuminate\Support\Str::limit($question->body, 80) }}
                        </a>
                    </td>
                    <td class="px-4 py-2.5">
                        Class {{ $question->grade?->number }}<br>
                        <span class="text-xs">{{ $question->subject?->translate('name') }}</span>
                    </td>
                    <td class="px-4 py-2.5">{{ $question->difficulty->label() }}</td>
                    <td class="px-4 py-2.5 text-right">{{ $question->correct_count + $question->wrong_count }}</td>
                    <td class="px-4 py-2.5 text-right font-medium {{ $rate < 30 ? 'text-rose-600' : 'text-slate-600' }}">
                        {{ $rate }}%
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-4 py-10 text-center text-slate-500">
                    No question has been answered {{ $minimum }} times yet.
                </td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($questions->hasPages())<div class="mt-4">{{ $questions->links() }}</div>@endif
@endsection
