<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SaveQuestion;
use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Http\Requests\Admin\StoreQuestionRequest;
use App\Http\Requests\Admin\UpdateQuestionRequest;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\Topic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The question bank screens.
 *
 * Not built on the shared CrudController: a question carries its options, its
 * per-type payload and a publish workflow, so it earns a controller of its own.
 * The validation and the save logic are the same classes the seeders use.
 */
final class QuestionController extends AdminController
{
    private const RELATIONS = ['grade', 'subject', 'topic', 'examCategory', 'options'];

    /** The same relations plus the sets, for the form only - the listing has no column for them. */
    private const FORM_RELATIONS = [...self::RELATIONS, 'groups'];

    public function index(Request $request): View
    {
        // Which filters exist is declared on the Question model, so the panel and
        // any future list endpoint cannot drift apart. The form fields keep their
        // plain names - ?status=draft - and still reach it.
        $questions = $this->filtered(
            Question::query()
                ->with(self::RELATIONS)
                // Handled here rather than as a declared filter: "no class" is a
                // value the query builder cannot express as an exact match.
                ->when(
                    $request->string('grade_id')->value() === 'none',
                    fn ($q) => $q->whereNull('grade_id'),
                ),
            $request->string('grade_id')->value() === 'none'
                ? $request->duplicate(array_diff_key($request->query(), ['grade_id' => '']))
                : $request,
        )
            ->paginate(25)
            ->withQueryString();

        return $this->view('questions.index', [
            'questions' => $questions,
            ...$this->formData(),
        ]);
    }

    public function create(): View
    {
        return $this->view('questions.form', [
            'question' => new Question(['medium' => Medium::Malayalam, 'status' => ContentStatus::Draft]),
            ...$this->formData(),
        ]);
    }

    public function store(StoreQuestionRequest $request, SaveQuestion $save): RedirectResponse
    {
        $question = $save->create($request->validated(), $request->user()->id);
        $this->storeImage($request, $question);
        $this->syncGroups($request, $question);

        return $this->done('admin.questions.edit', 'Question created. Publish it when it is ready.', [$question]);
    }

    public function edit(Question $question): View
    {
        return $this->view('questions.form', [
            'question' => $question->load(self::FORM_RELATIONS),
            'twins' => $question->translation_group_id === null
                ? collect()
                : $question->translations()->get(),
            ...$this->formData(),
        ]);
    }

    public function update(UpdateQuestionRequest $request, Question $question, SaveQuestion $save): RedirectResponse
    {
        $save->update($question, $request->validated());
        $this->storeImage($request, $question);
        $this->syncGroups($request, $question);

        return $this->done('admin.questions.edit', 'Question updated.', [$question]);
    }

    /**
     * Puts the question in the chosen set, and out of any other.
     *
     * `sync` rather than `syncWithoutDetaching`: the form offers one set, so
     * choosing "not in a set" has to actually remove it. A question CAN sit in
     * several sets - the group screen attaches them - and the form warns when it
     * is about to reduce that to one rather than doing it silently.
     *
     * Keyed off the form's own marker, because "— Not in a set —" posts an empty
     * string that is otherwise indistinguishable from a request that never
     * offered the field, and a partial update must not empty the list.
     */
    private function syncGroups(StoreQuestionRequest $request, Question $question): void
    {
        if (! $request->boolean('groups_shown')) {
            return;
        }

        $groupId = $request->validated('question_group_id');

        $question->groups()->sync($groupId === null ? [] : [$groupId]);
    }

    /** Removes the picture without touching anything else about the question. */
    public function deleteImage(Question $question): RedirectResponse
    {
        $question->clearMediaCollection(Question::IMAGE);

        return back()->with('status', 'Image removed.');
    }

    /**
     * The collection is single-file, so a new upload replaces the old one rather
     * than piling up - a question has one picture or none.
     */
    private function storeImage(Request $request, Question $question): void
    {
        if ($request->hasFile('image')) {
            $question->addMediaFromRequest('image')->toMediaCollection(Question::IMAGE);
        }
    }

    /** Archived, not deleted - past answers reference it and its stats feed reports. */
    public function destroy(Question $question): RedirectResponse
    {
        $this->authorize('delete', $question);

        $question->archive();

        return $this->done('admin.questions.index', 'Question archived.');
    }

    /** Publish - the only status the student feed will serve. */
    public function activate(Request $request, Question $question): RedirectResponse
    {
        // Writing a question and deciding thousands of students should see it are
        // different decisions, so publishing is admin-only.
        $this->authorize('publish', $question);

        $question->forceFill([
            'status' => ContentStatus::Active,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ])->save();

        return back()->with('status', 'Question is now live.');
    }

    public function deactivate(Question $question): RedirectResponse
    {
        $this->authorize('publish', $question);

        $question->deactivate();

        return back()->with('status', 'Question taken off the feed.');
    }

    /**
     * Ties this question to the same question in the other medium, so a student who
     * answers one is never served its twin.
     */
    public function linkTranslation(Request $request, Question $question): RedirectResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'integer', 'different:question', 'exists:questions,id'],
        ]);

        $twin = Question::query()->findOrFail($data['question_id']);

        if ($twin->medium === $question->medium) {
            return back()->withErrors(['question_id' => 'Linked questions must be in different mediums.']);
        }

        $question->linkTranslation($twin);

        return back()->with('status', 'Questions linked as translations.');
    }

    public function unlinkTranslation(Question $question): RedirectResponse
    {
        $question->forceFill(['translation_group_id' => null])->save();

        return back()->with('status', 'Translation link removed.');
    }

    /** @return array<string, mixed> */
    private function formData(): array
    {
        return [
            'grades' => Grade::query()->active()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
            'subjects' => Subject::query()->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'topics' => Topic::query()->active()->ordered()->get()
                ->mapWithKeys(fn (Topic $t): array => [$t->id => $t->translate('name')])->all(),
            'examCategories' => ExamCategory::query()->active()->ordered()->get()
                ->mapWithKeys(fn (ExamCategory $c): array => [$c->id => $c->code])->all(),
            // Every set, grouped by medium so the form can offer only the ones
            // that match the question - a set and its questions share a language.
            'groupsByMedium' => QuestionGroup::query()
                ->ordered()
                ->get()
                ->groupBy(fn (QuestionGroup $g): string => $g->medium->value)
                ->map(fn ($groups) => $groups->mapWithKeys(
                    fn (QuestionGroup $g): array => [$g->id => "{$g->name} · {$g->type->label()}"],
                )->all())
                ->all(),
            // The XP curve, lowest first. Titled where a level has one, because
            // "Level 3 · Bright" is what an editor recognises.
            'levels' => Level::query()->orderBy('level_number')->get()
                ->mapWithKeys(function (Level $l): array {
                    $title = $l->translate('title');

                    return [$l->id => $title === null || $title === ''
                        ? "Level {$l->level_number}"
                        : "Level {$l->level_number} · {$title}"];
                })->all(),
            'mediums' => Medium::options(),
            'types' => QuestionType::options(),
            'difficulties' => Difficulty::options(),
            'statuses' => ContentStatus::options(),
        ];
    }
}
