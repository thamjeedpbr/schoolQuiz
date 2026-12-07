@extends('admin.layout')

@section('title', 'Settings')
@section('heading', 'Settings')
@section('subheading', 'Site-wide switches. Changes take effect for students straight away.')

@section('content')
    <form method="POST" action="{{ route('admin.settings.update') }}" class="max-w-3xl space-y-5">
        @csrf
        @method('PUT')

        <div class="bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4">
            <h2 class="font-medium text-slate-900">Answers</h2>

            <x-admin.field name="show_answer_explanations" type="checkbox"
                           label="Show the explanation after a student answers"
                           :value="$showAnswerExplanations"
                           help="Off: no student sees any explanation. On: each question's explanation is shown, except on questions where “Show the explanation after answering” has been unticked." />
        </div>

        <button type="submit"
                class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
            Save settings
        </button>
    </form>
@endsection
