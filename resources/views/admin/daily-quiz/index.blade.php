@extends('admin.layout')

@section('title', 'Daily quiz')
@section('heading', 'Daily quiz')
@section('subheading', 'What the '.($category->short_name ?: $category->code).' daily quiz is built from, and how many questions that leaves for each class.')

@use('App\Enums\Difficulty')
@use('App\Enums\QuestionType')
@use('App\Support\DailyQuizRules')

@php
    $canEdit = auth()->user()->can('manage-records', \App\Models\ExamCategory::class);
    $posted = session()->hasOldInput();
    $ticked = fn (string $name, $value, bool $saved): bool => $posted ? in_array((string) $value, array_map('strval', (array) old($name, [])), true) : $saved;
@endphp

@section('content')
    <x-admin.jump-links :links="['counts' => 'Questions per class', 'rules' => 'Rules']" />

    <x-admin.panel id="counts" title="Questions for a new set" subtitle="Published and verified questions that match the rules below.">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs text-slate-500">
                    <tr>
                        <th class="px-4 py-2">Class</th>
                        <th class="px-4 py-2">Medium</th>
                        <th class="px-4 py-2 text-right">{{ $category->uses_grades ? 'Own class' : 'Matching' }}</th>
                        <th class="px-4 py-2 text-right">Can draw from</th>
                        <th class="px-4 py-2 text-right">Will be shown</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($counts as $row)
                        <tr @class(['bg-rose-50' => $row['served'] < $rules->size])>
                            <td class="px-4 py-2">{{ $row['class'] }}</td>
                            <td class="px-4 py-2">{{ $row['medium'] }}</td>
                            <td class="px-4 py-2 text-right">{{ number_format($row['own']) }}</td>
                            <td class="px-4 py-2 text-right">{{ number_format($row['total']) }}</td>
                            <td class="px-4 py-2 text-right font-medium">{{ $row['served'] }} of {{ $rules->size }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-admin.panel>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-admin.panel title="Today's sets" subtitle="Fixed once the first child opens them.">
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($today as $set)
                    <li class="flex justify-between px-4 py-2">
                        <span>{{ $set->grade ? 'Class '.$set->grade->number : 'Everyone' }}, {{ $set->medium->label() }}</span>
                        <span class="font-medium">{{ $set->questions_count }} {{ str('question')->plural($set->questions_count) }}</span>
                    </li>
                @empty
                    <li class="px-4 py-2 text-slate-500">Nobody has opened today's quiz yet.</li>
                @endforelse
            </ul>
        </x-admin.panel>

        <x-admin.panel title="Left out" subtitle="This category's questions that do not count. One can appear under more than one reason.">
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($leftOut as $reason => $number)
                    <li class="flex justify-between px-4 py-2">
                        <span>{{ $reason }}</span>
                        <span class="font-medium">{{ number_format($number) }}</span>
                    </li>
                @empty
                    <li class="px-4 py-2 text-slate-500">Nothing is left out.</li>
                @endforelse
            </ul>
        </x-admin.panel>
    </div>

    <form id="rules" method="POST" data-guard action="{{ route('admin.daily-quiz.update') }}" class="scroll-mt-4 card p-4 space-y-5">
        @csrf
        @method('PUT')

        @if ($errors->any())
            <ul class="text-sm text-rose-600">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        <fieldset @disabled(! $canEdit) class="space-y-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="size" label="Questions a day" type="number" :value="$rules->size" required />
                @if ($category->uses_grades)
                    <x-admin.field name="classes" label="Classes to draw from" type="select" :options="DailyQuizRules::CLASS_CHOICES" :value="$rules->classes" required />
                @else
                    <input type="hidden" name="classes" value="{{ $rules->classes }}">
                @endif
            </div>

            @foreach ([
                'subjects' => ['Subjects', $subjects->mapWithKeys(fn ($s) => [$s->id => $s->translate('name')])->all()],
                'difficulties' => ['Difficulty', collect(Difficulty::cases())->mapWithKeys(fn ($d) => [$d->value => ucfirst($d->value)])->all()],
                'types' => ['Question types', collect(DailyQuizRules::typeChoices())->mapWithKeys(fn ($t) => [$t => QuestionType::from($t)->label()])->all()],
            ] as $name => [$title, $options])
                <div>
                    <p class="text-sm font-medium text-slate-700">{{ $title }}</p>
                    <div class="mt-1 flex flex-wrap gap-4">
                        @foreach ($options as $value => $label)
                            @php $saved = $name === 'subjects' ? ! in_array($value, $rules->excludedSubjectIds, true) : in_array($value, $rules->{$name}, true); @endphp
                            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="{{ $name }}[]" value="{{ $value }}" @checked($ticked($name, $value, $saved))
                                       class="rounded border-slate-300 text-slate-800 focus:ring-brand-200">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </div>
            @endforeach

            <div>
                <p class="text-sm font-medium text-slate-700">Also include</p>
                <div class="mt-1 grid gap-2 sm:grid-cols-2">
                    <x-admin.field name="premium" label="Premium questions" type="checkbox" :value="$rules->premium" help="Every child gets the daily quiz, so children without a plan would see these." />
                    <x-admin.field name="level_pinned" label="Questions pinned to a level" type="checkbox" :value="$rules->levelPinned" help="Children on every level would get them." />
                    <x-admin.field name="group_only" label="Group-only questions" type="checkbox" :value="$rules->groupOnly" help="Shown on their own, without their group's passage or video." />
                    <x-admin.field name="photo" label="Photo questions" type="checkbox" :value="$rules->photo" help="Image identification, and any question with a picture." />
                </div>
            </div>
        </fieldset>

        @if ($canEdit)
            <button class="btn btn-primary">Save rules</button>
        @else
            <p class="text-sm text-slate-500">Only an administrator can change these.</p>
        @endif
    </form>
@endsection
