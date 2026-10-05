@extends('admin.layout')

@section('title', 'AI generation history')
@section('heading', 'AI generation history')
@section('subheading', 'Every batch ever run — who asked, what it cost, what entered the bank.')

@section('actions')
    <a href="{{ route('admin.ai.generate') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Generate questions
    </a>
@endsection

@section('content')
    <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-3">When</th>
                    <th class="px-4 py-3">Request</th>
                    <th class="px-4 py-3">Model</th>
                    <th class="px-4 py-3">By</th>
                    <th class="px-4 py-3">Tokens</th>
                    <th class="px-4 py-3">Kept</th>
                    <th class="px-4 py-3">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($batches as $batch)
                    <tr class="hover:bg-slate-50">
                        <td class="whitespace-nowrap px-4 py-3 text-slate-600">
                            <a href="{{ route('admin.ai.batches.show', $batch) }}" class="text-indigo-600 hover:underline">
                                {{ $batch->created_at->format('d M Y H:i') }}
                            </a>
                        </td>
                        <td class="px-4 py-3 min-w-64 whitespace-normal text-slate-700">
                            {{ $batch->count }} × {{ str($batch->type)->replace('_', ' ') }} ·
                            {{ $batch->subject?->translate('name') ?? '—' }} ·
                            {{ $batch->grade ? 'Class '.$batch->grade->number : 'Any class' }} ·
                            {{ implode('+', $batch->mediums) }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ $batch->model->name }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ $batch->requester?->name ?? '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-600">
                            {{ $batch->totalTokens() > 0 ? number_format($batch->totalTokens()) : '—' }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-slate-600">
                            {{ $batch->confirmed_question_ids !== null ? count($batch->confirmed_question_ids) : '—' }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <x-admin.ai-status :status="$batch->status" />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-4 py-8 text-center text-slate-500">
                            No batches yet — generate the first one.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $batches->links() }}</div>
@endsection
