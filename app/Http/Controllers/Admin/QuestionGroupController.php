<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\Medium;
use App\Enums\QuestionGroupType;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;

/**
 * Curated sets of questions - a passage or a video, then the questions about it.
 *
 * Two screens' worth of work in one controller: the ordinary CRUD form, plus
 * attaching questions from the bank. The attach side is its own route because a
 * group draws from twelve thousand questions, and a checkbox grid of the whole
 * bank is not a screen - so it is a filtered search that adds what is ticked,
 * one page at a time.
 */
final class QuestionGroupController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return QuestionGroup::class;
    }

    protected function routeName(): string
    {
        return 'admin.question-groups';
    }

    protected function viewPath(): string
    {
        return 'question-groups';
    }

    protected function label(): string
    {
        return 'Question group';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'type' => ['required', Rule::enum(QuestionGroupType::class)],
            // One medium per group, like a question. The name and the passage are
            // written in it, and only children reading that medium are shown it.
            'medium' => ['required', Rule::enum(Medium::class)],

            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],

            // Required by the type that needs it, ignored by the ones that do not
            // - a quiz group with a stray passage would render an empty reader.
            'reference_text' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === QuestionGroupType::ReadAndAnswer->value),
                'nullable', 'string', 'max:20000',
            ],
            'video_url' => [
                Rule::requiredIf(fn (): bool => $request->input('type') === QuestionGroupType::WatchAndAnswer->value),
                'nullable', 'string', 'max:500', 'url',
            ],

            'grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')],
            'subject_id' => ['nullable', 'integer', Rule::exists('subjects', 'id')],
            'exam_category_id' => ['nullable', 'integer', Rule::exists('exam_categories', 'id')],

            'order' => ['required', 'integer', 'min:0', 'max:999'],
            'is_active' => ['boolean'],
            'is_featured' => ['boolean'],

            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],

            // PNG and WebP only: the app draws this against its own background,
            // so the artwork needs an alpha channel. A JPEG arrives in a white box.
            'icon' => ['nullable', 'image', 'mimes:png,webp', 'max:1024'],

            // Read-and-answer only; refused rather than silently dropped on any
            // other type, so nobody uploads ten pictures that never appear.
            'photos' => [
                'nullable', 'array',
                Rule::prohibitedIf(fn (): bool => $request->input('type') !== QuestionGroupType::ReadAndAnswer->value),
                function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                    $existing = $record instanceof QuestionGroup ? $record->getMedia(QuestionGroup::PHOTOS)->count() : 0;

                    if (is_array($value) && $existing + count($value) > QuestionGroup::MAX_PHOTOS) {
                        $fail('A set can carry at most '.QuestionGroup::MAX_PHOTOS.' photos.');
                    }
                },
            ],
            'photos.*' => ['image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
        ];
    }

    /** @return Builder<QuestionGroup> */
    protected function query(Request $request): Builder
    {
        // Filters (`subject_id`, `type`, `medium`) come from the model's own
        // `$filterable` through the CRUD listing - this only sets the base.
        return QuestionGroup::query()->withCount('questions')->with(['grade', 'subject']);
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'types' => QuestionGroupType::options(),
            'mediums' => Medium::options(),
            'grades' => Grade::query()->active()->orderBy('number')
                ->pluck('number', 'id')->map(fn (int $n): string => "Class {$n}")->all(),
            'subjects' => Subject::query()->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'examCategories' => ExamCategory::query()->active()->ordered()->get()
                ->mapWithKeys(fn (ExamCategory $c): array => [$c->id => $c->translate('name')])->all(),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->rules($request));

        $group = QuestionGroup::query()->create([
            ...$this->attributes($validated, $request),
            'created_by' => $request->user()?->getKey(),
        ]);

        $this->storeIcon($request, $group);
        $this->storePhotos($request, $group);

        // Straight to the edit screen rather than the listing: a group with no
        // questions in it is not finished, and picking them is the next thing
        // the person doing this needs to do.
        return $this->done('admin.question-groups.edit', 'Group created. Now add its questions.', [$group->id]);
    }

    public function update(Request $request, QuestionGroup $questionGroup): RedirectResponse
    {
        $validated = $request->validate($this->rules($request, $questionGroup));

        $questionGroup->update($this->attributes($validated, $request));
        $this->storeIcon($request, $questionGroup);
        $this->storePhotos($request, $questionGroup);

        return $this->done('admin.question-groups.index', 'Group updated.');
    }

    /**
     * The edit screen, plus the question picker and what is already attached.
     *
     * The picker is a filtered search rather than a list of everything: the bank
     * runs to thousands of rows, and the person building a comprehension group
     * knows what they are looking for.
     */
    public function edit(Request $request): View
    {
        /** @var QuestionGroup $record */
        $record = $this->record($request);

        $candidates = null;

        // Only search once something has been asked for. An unfiltered first page
        // of the bank is noise, and it invites ticking a question at random.
        if ($request->hasAny(['search', 'subject_id_filter', 'grade_id_filter', 'is_general'])) {
            $candidates = Question::query()
                ->with(['grade', 'subject'])
                // This set's language, plus questions written in none - those
                // suit a set in either language.
                ->where(fn (Builder $q) => $q
                    ->whereNull('medium')
                    ->orWhere('medium', $record->medium))
                ->when(
                    $request->filled('search'),
                    fn (Builder $q) => $q->search((string) $request->string('search')),
                )
                ->when(
                    $request->integer('subject_id_filter'),
                    fn (Builder $q, int $id) => $q->where('subject_id', $id),
                )
                ->when(
                    $request->integer('grade_id_filter'),
                    fn (Builder $q, int $id) => $q->where('grade_id', $id),
                )
                ->when(
                    $request->filled('is_general'),
                    fn (Builder $q) => $q->where('is_general', $request->boolean('is_general')),
                )
                ->whereNotIn('id', $record->questions()->pluck('questions.id'))
                ->latest('id')
                ->paginate(15)
                ->withQueryString();
        }

        return $this->view("{$this->viewPath()}.form", [
            'record' => $record,
            'label' => $this->label(),
            'routeName' => $this->routeName(),
            'attached' => $record->questions()->with(['grade', 'subject'])->get(),
            'candidates' => $candidates,
            ...$this->formData(),
        ]);
    }

    /**
     * Adds the ticked questions to the group.
     *
     * syncWithoutDetaching, never sync: the form only ever shows one filtered
     * page, so sync would silently drop everything the current filter does not
     * happen to match.
     */
    public function attachQuestions(Request $request, QuestionGroup $questionGroup): RedirectResponse
    {
        $validated = $request->validate([
            'questions' => ['required', 'array', 'min:1'],
            'questions.*' => ['integer', 'exists:questions,id'],
        ]);

        // New questions go on the end, keeping the order already set.
        $next = (int) $questionGroup->questions()->max('question_group_question.order') + 1;

        /** @var list<int> $ids */
        $ids = array_values($validated['questions']);
        $pivot = [];

        foreach ($ids as $i => $id) {
            $pivot[$id] = ['order' => $next + $i];
        }

        $questionGroup->questions()->syncWithoutDetaching($pivot);

        return back()->with('status', count($ids).' question(s) added.');
    }

    /** Takes one question out of the group. The question itself is untouched. */
    public function detachQuestion(Request $request, QuestionGroup $questionGroup): RedirectResponse
    {
        $questionGroup->questions()->detach($request->integer('question_id'));

        return back()->with('status', 'Question removed from the group.');
    }

    /** Reorders the group's questions from the numbers typed against each row. */
    public function reorderQuestions(Request $request, QuestionGroup $questionGroup): RedirectResponse
    {
        $validated = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['integer', 'min:0', 'max:999'],
        ]);

        foreach ($validated['order'] as $questionId => $position) {
            $questionGroup->questions()->updateExistingPivot((int) $questionId, ['order' => (int) $position]);
        }

        return back()->with('status', 'Order saved.');
    }

    public function deleteIcon(QuestionGroup $questionGroup): RedirectResponse
    {
        $questionGroup->clearMediaCollection(QuestionGroup::ICON);

        return back()->with('status', 'Icon removed.');
    }

    /**
     * Removes one photo. Scoped to this group's own collection, so a media id
     * from another record cannot be deleted through this route.
     */
    public function deletePhoto(QuestionGroup $questionGroup, int $media): RedirectResponse
    {
        $questionGroup->getMedia(QuestionGroup::PHOTOS)
            ->firstWhere('id', $media)
            ?->delete();

        return back()->with('status', 'Photo removed.');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        // `icon` and `photos` are files, not columns.
        unset($validated['icon'], $validated['photos']);

        // Clear the content field the chosen type does not use, so switching a
        // group from "read and answer" to "quiz" does not leave a passage behind
        // that nothing renders and nobody can see to delete.
        $type = QuestionGroupType::from((string) $validated['type']);

        if (! $type->needsReferenceText()) {
            $validated['reference_text'] = null;
        }

        if (! $type->needsVideo()) {
            $validated['video_url'] = null;
        }

        return $validated;
    }

    /**
     * Appends uploaded photos to the carousel. Photos left on a set that has
     * since changed type are kept but not served (`QuestionGroup::photos()`), so
     * switching back does not lose them.
     */
    private function storePhotos(Request $request, QuestionGroup $group): void
    {
        foreach ((array) $request->file('photos', []) as $file) {
            $group->addMedia($file)->toMediaCollection(QuestionGroup::PHOTOS);
        }
    }

    private function storeIcon(Request $request, QuestionGroup $group): void
    {
        if ($request->hasFile('icon')) {
            $group->addMediaFromRequest('icon')->toMediaCollection(QuestionGroup::ICON);
        }
    }
}
