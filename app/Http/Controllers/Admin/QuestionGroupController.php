<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ReviewGroupQuestions;
use App\Actions\SaveQuestionGroup;
use App\Enums\Medium;
use App\Enums\QuestionGroupType;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Grade;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Support\AdminCategory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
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
        // Shared with the AI connector's group tools - see SaveQuestionGroup.
        return SaveQuestionGroup::rules($request, $record instanceof QuestionGroup ? $record : null);
    }

    protected function inWorkingCategory(): bool
    {
        return true;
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
            // Only sets of the working category are on this screen, so its lists are too.
            'subjects' => Subject::query()->inExamCategory(AdminCategory::id())->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'formCategory' => AdminCategory::current(),
        ];
    }

    public function store(Request $request, SaveQuestionGroup $save): RedirectResponse
    {
        $validated = $request->validate($this->rules($request));

        $group = $save->create(
            $this->creating($validated),
            $request->user()?->getKey(),
            $request->file('icon'),
            $this->photos($request),
        );

        // Straight to the edit screen rather than the listing: a group with no
        // questions in it is not finished, and picking them is the next thing
        // the person doing this needs to do.
        return $this->done('admin.question-groups.edit', 'Group created. Now add its questions.', [$group->id]);
    }

    public function update(Request $request, QuestionGroup $questionGroup, SaveQuestionGroup $save): RedirectResponse
    {
        $this->ensureOnScreen($questionGroup);

        $validated = $request->validate($this->rules($request, $questionGroup));

        $save->update($questionGroup, $validated, $request->file('icon'), $this->photos($request));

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
                // A set holds its own category's questions only.
                ->inExamCategory($record->exam_category_id)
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
            'attached' => $record->questions()->with(['grade', 'subject', 'verifier:id,name', 'options', 'media'])->get(),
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
        $this->ensureOnScreen($questionGroup);

        $validated = $request->validate([
            'questions' => ['required', 'array', 'min:1'],
            'questions.*' => ['integer', Rule::exists('questions', 'id')->where(
                fn ($q) => $q->whereIn('id', Question::query()->inExamCategory($questionGroup->exam_category_id)->select('id')),
            )],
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
        $this->ensureOnScreen($questionGroup);

        $questionGroup->questions()->detach($request->integer('question_id'));

        return back()->with('status', 'Question removed from the group.');
    }

    /**
     * The row's "this group only / also in the feed" switch (`is_general`).
     *
     * A question written for a set starts group-only; this lets the person who
     * wrote it release it to the general feed (or take it back) without opening
     * the question form. Scoped to questions in this group, so the route cannot
     * be used to flip an arbitrary question in the bank.
     */
    public function toggleGeneral(Request $request, QuestionGroup $questionGroup, Question $question): RedirectResponse
    {
        $this->ensureOnScreen($questionGroup);

        abort_unless($questionGroup->questions()->whereKey($question->id)->exists(), 404);

        $this->authorize('update', $question);

        $question->forceFill(['is_general' => ! $question->is_general])->save();

        return back()->with('status', $question->is_general
            ? "Question #{$question->id} is now also served in the general feed."
            : "Question #{$question->id} is now shown only inside its group.");
    }

    /**
     * Publish, unpublish, verify or un-verify the group's questions in place.
     *
     * One route for a row's own button and the buttons above the list: a row is
     * just a list of one. Who may do what is asked per question in the action.
     */
    public function reviewQuestions(Request $request, QuestionGroup $questionGroup, ReviewGroupQuestions $review): RedirectResponse
    {
        $this->ensureOnScreen($questionGroup);

        $validated = $request->validate([
            'action' => ['required', Rule::in(ReviewGroupQuestions::ACTIONS)],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*' => ['integer'],
        ], ['questions.required' => 'Tick at least one question first.']);

        $result = $review(
            $questionGroup,
            array_values(array_map(intval(...), $validated['questions'])),
            $validated['action'],
            $request->user(),
        );

        // Back to the list itself: the form above it is a screen and a half
        // long, so the message is shown there too rather than at the page top.
        return back()
            ->withFragment('group-questions')
            ->with('questions_status', $this->reviewSummary($validated['action'], $result));
    }

    /** @param array{changed: int, unchanged: int, refused: int, unverified: int} $result */
    private function reviewSummary(string $action, array $result): string
    {
        $done = match ($action) {
            ReviewGroupQuestions::PUBLISH => 'published',
            ReviewGroupQuestions::UNPUBLISH => 'unpublished',
            ReviewGroupQuestions::VERIFY => 'verified',
            default => 'marked as not verified',
        };

        $parts = ["{$result['changed']} question(s) {$done}."];

        if ($result['unchanged'] > 0) {
            $parts[] = "{$result['unchanged']} needed no change.";
        }

        if ($result['refused'] > 0) {
            $parts[] = "{$result['refused']} refused — you do not have permission to do this.";
        }

        if ($result['unverified'] > 0) {
            $parts[] = "{$result['unverified']} still hidden from students until verified.";
        }

        return implode(' ', $parts);
    }

    /** Reorders the group's questions from the numbers typed against each row. */
    public function reorderQuestions(Request $request, QuestionGroup $questionGroup): RedirectResponse
    {
        $this->ensureOnScreen($questionGroup);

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
        $this->ensureOnScreen($questionGroup);

        $questionGroup->clearMediaCollection(QuestionGroup::ICON);

        return back()->with('status', 'Icon removed.');
    }

    /**
     * Removes one photo. Scoped to this group's own collection, so a media id
     * from another record cannot be deleted through this route.
     */
    public function deletePhoto(QuestionGroup $questionGroup, int $media): RedirectResponse
    {
        $this->ensureOnScreen($questionGroup);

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
        return SaveQuestionGroup::attributes($validated);
    }

    /** @return list<UploadedFile> */
    private function photos(Request $request): array
    {
        return array_values(array_filter(
            (array) $request->file('photos', []),
            fn (mixed $f): bool => $f instanceof UploadedFile,
        ));
    }
}
