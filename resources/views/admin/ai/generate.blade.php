@extends('admin.layout')

@section('title', 'Generate with AI')
@section('heading', 'Generate questions with AI')
@section('subheading', 'Describe what you need, review what comes back, keep what is good. Everything lands as a draft until somebody publishes it.')

@section('actions')
    {{-- Reached from the question bank now, not the sidebar, so the way back
         has to be on the page. --}}
    <a href="{{ route('admin.questions.index') }}" class="text-sm text-slate-600 hover:underline">
        &larr; Question bank
    </a>
    <a href="{{ route('admin.ai.batches.index') }}" class="text-sm text-slate-600 hover:underline">
        Generation history
    </a>
@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">

            @if ($models->isEmpty())
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700">
                    <p class="font-medium text-slate-900">No AI model is set up yet.</p>
                    <p class="mt-1">
                        An administrator needs to add one under
                        @can('viewAny', App\Models\AiModel::class)
                            <a href="{{ route('admin.ai-models.create') }}" class="text-indigo-600 hover:underline">AI models</a>
                        @else
                            <strong>AI models</strong>
                        @endcan
                        — a provider, a model id and an API key.
                    </p>
                </div>
            @else
                <form method="POST" action="{{ route('admin.ai.generate.store') }}"
                      class="space-y-5 rounded-lg border border-slate-200 bg-white p-5">
                    @csrf

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-admin.field name="ai_model_id" label="Model" type="select" required
                                       :options="$models->pluck('name', 'id')->all()"
                                       :value="$defaultModel?->id" />

                        <x-admin.field name="count" label="How many questions" type="number" required
                                       :value="10"
                                       help="Up to {{ config('quiz.ai.max_count') }} per batch." />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-admin.field name="type" label="Question type" type="select" required
                                       :options="$types"
                                       help="Image identification is not offered — the AI cannot attach the picture. Add those by hand." />

                        <x-admin.field name="difficulty" label="Difficulty" type="select" required
                                       :options="$difficulties" value="easy" />
                    </div>

                    <div>
                        <span class="block text-sm font-medium text-slate-700">Languages <span class="text-rose-500">*</span></span>
                        <div class="mt-1 flex flex-wrap gap-4">
                            @foreach ($mediums as $value => $label)
                                <label class="flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" name="mediums[]" value="{{ $value }}"
                                           @checked(in_array($value, old('mediums', ['ml']), true))
                                           class="rounded border-slate-300">
                                    {{ $label }}
                                </label>
                            @endforeach
                        </div>
                        <p class="mt-1 text-xs text-slate-500">
                            Tick both and each question is written in both languages and saved as a
                            linked pair — a child is served their own medium and never sees the same
                            question twice.
                        </p>
                        @error('mediums')
                            <p class="mt-1 text-sm text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-admin.field name="grade_id" label="Class" type="select"
                                       :options="$grades" placeholder="— Any class —"
                                       help="Leave on “Any class” for general knowledge served to every student." />

                        <x-admin.field name="subject_id" label="Subject" type="select" required
                                       :options="$subjects" />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-admin.field name="topic_id" label="Topic" type="select"
                                       :options="$topics" />

                        <x-admin.field name="exam_category_id" label="Exam pattern" type="select"
                                       :options="$examCategories"
                                       help="LSS, USS… steers the style and tags the questions." />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-admin.field name="year" label="Year" type="number"
                                       help="Optional — “model it on the 2023 paper”." />

                        <x-admin.field name="source" label="Source tag"
                                       help="Optional — stored on each question, e.g. “LSS pattern, AI”." />
                    </div>

                    <x-admin.field name="instructions" label="Extra instructions" type="textarea" :rows="3"
                                   help="Anything else the model should know — a chapter, a theme, “avoid questions about dates”." />

                    <button class="rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500">
                        Generate
                    </button>
                </form>
            @endif
        </div>

        <div class="space-y-6">

            {{-- The model registry, on the one screen that uses it. It had its
                 own sidebar entry, which put an API-key setting at the same
                 level as the question bank itself. Administrators only: editors
                 pick a model here but never see the keys. --}}
            @can('viewAny', App\Models\AiModel::class)
                <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                    <div class="mb-3 flex items-baseline justify-between gap-2">
                        <h2 class="text-base font-semibold text-slate-900">AI models</h2>
                        <a href="{{ route('admin.ai-models.index') }}" class="text-xs text-indigo-600 hover:underline">
                            Manage
                        </a>
                    </div>

                    @forelse ($registry as $model)
                        <a href="{{ route('admin.ai-models.edit', $model) }}"
                           class="-mx-1.5 flex items-center justify-between gap-2 rounded px-1.5 py-1.5 hover:bg-slate-50">
                            <span class="min-w-0">
                                <span class="block truncate text-slate-800">{{ $model->name }}</span>
                                <span class="block truncate text-xs text-slate-500">{{ $model->provider->label() }}</span>
                            </span>
                            @unless ($model->is_active)
                                <span class="shrink-0 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500">off</span>
                            @elseif ($model->is_default)
                                <span class="shrink-0 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">default</span>
                            @endunless
                            @if ($model->last_error)
                                <span class="shrink-0 rounded bg-rose-100 px-1.5 py-0.5 text-xs text-rose-700">error</span>
                            @endif
                        </a>
                    @empty
                        <p class="text-slate-500">None yet.</p>
                    @endforelse

                    <a href="{{ route('admin.ai-models.create') }}"
                       class="mt-3 inline-block rounded border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
                        Add a model
                    </a>
                </div>
            @endcan

            <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                <h2 class="mb-3 text-base font-semibold text-slate-900">How it works</h2>
                <ol class="list-inside list-decimal space-y-2 text-slate-600">
                    <li>The model is asked for questions matching your choices, shown a few real
                        questions from the bank so the style matches.</li>
                    <li>Generation runs in the background — the next page refreshes itself when
                        the questions are ready.</li>
                    <li>You review every question, fix wording if needed, untick the bad ones,
                        and confirm.</li>
                    <li>Confirmed questions land in the bank as <strong>drafts</strong> — nothing
                        reaches students until it is published, same as the Excel import.</li>
                </ol>
            </div>

            @if ($recent->isNotEmpty())
                <div class="rounded-lg border border-slate-200 bg-white p-5 text-sm">
                    <h2 class="mb-3 text-base font-semibold text-slate-900">Recent batches</h2>
                    <ul class="space-y-2">
                        @foreach ($recent as $batch)
                            <li>
                                <a href="{{ route('admin.ai.batches.show', $batch) }}"
                                   class="flex items-center justify-between gap-2 rounded p-1.5 hover:bg-slate-50">
                                    <span class="text-slate-700">
                                        {{ $batch->count }} × {{ $batch->subject?->translate('name') ?? '—' }}
                                    </span>
                                    <x-admin.ai-status :status="$batch->status" />
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>
@endsection
