<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\BulkEditQuestions;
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
use App\Support\AdminCategory;
use App\Support\AppSettings;
use App\Support\Sanitizer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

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

    /**
     * What the listing draws, and no more. Options are NOT here: they are only
     * shown when a row is expanded, and `details()` loads them for that one
     * question - two hundred rows of options nobody opened is the expensive
     * half of the page.
     */
    private const LIST_RELATIONS = [
        'grade', 'subject', 'topic', 'examCategory', 'level', 'verifier:id,name',
        // Named in the row, so an editor sees which set a question sits in.
        'groups:question_groups.id,question_groups.name',
    ];

    /** The row counts the listing offers, and the only ones it will honour. */
    public const PER_PAGE = [25, 50, 100, 200];

    /**
     * What bulk add asks for once and then carries from one question to the
     * next: everything about where a question belongs, plus the type, which
     * is only the next question's default and can be changed on each.
     */
    private const BATCH_FIELDS = [
        'medium', 'grade_id', 'subject_id', 'topic_id', 'difficulty', 'exam_category_id',
        'status', 'level_id', 'is_general', 'question_group_id', 'year', 'source', 'type',
    ];

    /** Listing filters where `none` means "this column is empty". */
    private const NULLABLE_FILTERS = ['grade_id', 'level_id', 'exam_category_id', 'medium'];

    /** Listing status value meaning "anything but archived". */
    private const STATUS_CURRENT = 'current';

    /** Session key holding the current bulk-add batch. */
    private const BATCH = 'admin.questions.batch';

    /** The same relations plus the sets, for the form only - the listing has no column for them. */
    private const FORM_RELATIONS = [...self::RELATIONS, 'groups'];

    public function index(Request $request): View
    {
        // Which filters exist is declared on the Question model, so the panel and
        // any future list endpoint cannot drift apart. The form fields keep their
        // plain names - ?status=draft - and still reach it.
        $nullFilters = array_values(array_filter(
            self::NULLABLE_FILTERS,
            fn (string $column): bool => $request->string($column)->value() === 'none',
        ));

        $questions = $this->filtered(
            Question::query()
                ->select('questions.*')
                // The category the panel is working on: the bank is one per track.
                ->inExamCategory(AdminCategory::id())
                ->with(self::LIST_RELATIONS)
                // For the Delete link: only never-used questions get one.
                ->withUsageFlags()
                // Not a declared filter: "verified" is a null check on a
                // timestamp, which an exact-match filter cannot express.
                ->when(
                    $request->string('verified')->value() === 'yes',
                    fn ($q) => $q->whereNotNull('verified_at'),
                )
                ->when(
                    $request->string('verified')->value() === 'no',
                    fn ($q) => $q->whereNull('verified_at'),
                )
                // The explanation (the "instruction" under a question): written
                // and shown, written but hidden, or not written at all.
                ->when(
                    $request->string('explanation')->value() === 'shown',
                    fn ($q) => $q->whereNotNull('explanation')->where('explanation', '!=', '')->where('show_explanation', true),
                )
                ->when(
                    $request->string('explanation')->value() === 'hidden',
                    fn ($q) => $q->whereNotNull('explanation')->where('explanation', '!=', '')->where('show_explanation', false),
                )
                ->when(
                    $request->string('explanation')->value() === 'none',
                    fn ($q) => $q->where(fn ($w) => $w->whereNull('explanation')->orWhere('explanation', '')),
                )
                // Handled here rather than as declared filters: "no class", "no
                // level" and the like are values an exact match cannot express.
                // The question bank counts report links here with them.
                ->when($nullFilters !== [], function ($q) use ($nullFilters): void {
                    foreach ($nullFilters as $column) {
                        $q->whereNull("questions.{$column}");
                    }
                })
                // "Everything still in use" - what the counts report counts.
                ->when(
                    $request->string('status')->value() === self::STATUS_CURRENT,
                    fn ($q) => $q->where('questions.status', '!=', ContentStatus::Archived),
                ),
            $request->duplicate(array_diff_key(
                $request->query(),
                array_flip($nullFilters),
                $request->string('status')->value() === self::STATUS_CURRENT ? ['status' => ''] : [],
            )),
        )
            ->paginate($this->perPage($request))
            ->withQueryString();

        return $this->view('questions.index', [
            'questions' => $questions,
            'perPageOptions' => array_combine(self::PER_PAGE, array_map(
                static fn (int $n): string => "{$n} per page",
                self::PER_PAGE,
            )),
            'perPage' => $this->perPage($request),
            // For "Edit selected…": which subject each topic belongs to, so the
            // topic list follows the chosen subject, and every set with its
            // language, since the panel edits questions of mixed mediums.
            'topicSubjects' => Topic::query()->inExamCategory(AdminCategory::id())->active()->pluck('subject_id', 'id')->all(),
            'groupOptions' => QuestionGroup::query()->inExamCategory(AdminCategory::id())->ordered()->get()
                ->mapWithKeys(fn (QuestionGroup $g): array => [
                    $g->id => "{$g->name} · ".strtoupper($g->medium->value),
                ])->all(),
            ...$this->formData(AdminCategory::id()),
        ]);
    }

    /**
     * How many rows to show.
     *
     * Whitelisted rather than clamped: `?per_page=100000` would otherwise render
     * the whole bank into one page of HTML and take the browser down with it, and
     * a URL is not a trusted input just because only staff have the link.
     *
     * The bulk bar caps at 200 ids per request, so the largest page is still one
     * "select all, publish" away from being done in a single call.
     */
    private function perPage(Request $request): int
    {
        $asked = $request->integer('per_page');

        return in_array($asked, self::PER_PAGE, true) ? $asked : self::PER_PAGE[0];
    }

    /**
     * `?group=ID` starts a question written for one set: its medium, class,
     * subject and exam tag are copied from the set, the question is kept out of
     * the general feed (`is_general` off - "what did the passage say?" makes no
     * sense served cold), and saving returns to the set's screen.
     */
    public function create(Request $request): View
    {
        $group = $request->filled('group')
            ? QuestionGroup::query()->find($request->integer('group'))
            : null;

        $question = new Question([
            'medium' => Medium::Malayalam,
            'status' => ContentStatus::Draft,
            'exam_category_id' => AdminCategory::id(),
        ]);

        if ($group !== null) {
            $question->fill([
                'medium' => $group->medium,
                'grade_id' => $group->grade_id,
                'subject_id' => $group->subject_id,
                'exam_category_id' => $group->exam_category_id,
                'is_general' => false,
            ]);
        }

        return $this->view('questions.form', [
            'question' => $question,
            'forGroup' => $group,
            ...$this->formData($question->exam_category_id),
        ]);
    }

    public function store(StoreQuestionRequest $request, SaveQuestion $save): RedirectResponse
    {
        $question = $save->create($request->validated(), $request->user()->id);
        $this->storeImage($request, $question);
        $this->syncGroups($request, $question);

        // Written from a set's screen: back there, so the next one is a click away.
        if ($request->filled('return_to_group') && $question->groups()->whereKey($request->integer('return_to_group'))->exists()) {
            return $this->done(
                'admin.question-groups.edit',
                'Question added to this group. Verify and publish it when it is ready.',
                [$request->integer('return_to_group')],
            );
        }

        return $this->done('admin.questions.edit', 'Question created. Publish it when it is ready.', [$question]);
    }

    /**
     * Bulk add: choose where the questions belong once, then write them one
     * after another.
     *
     * Each question is saved the moment it is added - through the same request
     * and SaveQuestion as the single form - rather than all at the end, so a
     * slip on question twelve costs question twelve and not the eleven before
     * it. The batch (those choices and the ids written) lives in the session,
     * so a reload or a detour to the listing does not lose it; `?new=1` starts
     * over.
     */
    public function bulkCreate(Request $request): View
    {
        if ($request->boolean('new')) {
            $request->session()->forget(self::BATCH);
        }

        /** @var array{shared?: array<string, mixed>, ids?: list<int>} $batch */
        $batch = $request->session()->get(self::BATCH, []);
        $ids = $batch['ids'] ?? [];

        return $this->view('questions.bulk', [
            'question' => new Question,
            'shared' => $batch['shared'] ?? [
                'medium' => Medium::Malayalam->value,
                'status' => ContentStatus::Draft->value,
                'type' => QuestionType::Mcq->value,
                'is_general' => true,
            ],
            // Newest first: the one just written is the one worth checking.
            'added' => Question::query()
                ->with('grade')
                ->whereIn('id', $ids)
                ->latest('id')
                ->get(),
            'addedCount' => count($ids),
            ...$this->formData(AdminCategory::id()),
        ]);
    }

    public function bulkStore(StoreQuestionRequest $request, SaveQuestion $save): RedirectResponse
    {
        $question = $save->create($request->validated(), $request->user()->id);
        $this->storeImage($request, $question);
        $this->syncGroups($request, $question);

        /** @var array{ids?: list<int>} $batch */
        $batch = $request->session()->get(self::BATCH, []);

        $request->session()->put(self::BATCH, [
            // As posted, not as validated: these only pre-fill the next form,
            // which is validated again in full when it is saved.
            'shared' => $request->only(self::BATCH_FIELDS),
            'ids' => [...$batch['ids'] ?? [], $question->id],
        ]);

        return $this->done('admin.questions.bulk', "Question #{$question->id} added. Write the next one below.");
    }

    public function edit(Question $question, Request $request): View
    {
        return $this->view('questions.form', [
            'question' => $question->load(self::FORM_RELATIONS),
            // Opened from a set's screen: saving or cancelling goes back there.
            'forGroup' => $request->filled('group')
                ? $question->groups->firstWhere('id', $request->integer('group'))
                : null,
            'twins' => $question->translation_group_id === null
                ? collect()
                : $question->translations()->get(),
            // Its own category's lists, whichever the panel is on: a question
            // opened from a help desk ticket may be another track's.
            ...$this->formData($question->exam_category_id),
        ]);
    }

    public function update(UpdateQuestionRequest $request, Question $question, SaveQuestion $save): RedirectResponse
    {
        $save->update($question, $request->validated());
        $this->storeImage($request, $question);
        $this->syncGroups($request, $question);

        // Opened from a set's screen: back to its list, not the question's page.
        // The save may have moved it to another set, so only the set's own
        // existence is asked, not whether the question is still in it.
        $group = $request->filled('return_to_group')
            ? QuestionGroup::query()->find($request->integer('return_to_group'))
            : null;

        if ($group !== null) {
            return redirect()
                ->route('admin.question-groups.edit', $group)
                ->withFragment('group-questions')
                ->with('questions_status', "Question #{$question->id} updated.");
        }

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

        if ($groupId === null) {
            $question->groups()->sync([]);

            return;
        }

        // Joining a set puts it at the end of that set's order rather than at 0,
        // which would jump it ahead of everything already arranged.
        $already = $question->groups()->whereKey($groupId)->exists();
        $order = $already ? null : (int) DB::table('question_group_question')
            ->where('question_group_id', $groupId)->max('order') + 1;

        $question->groups()->sync($already ? [$groupId] : [$groupId => ['order' => $order]]);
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

    /**
     * Gone for good - for a question nobody has ever used: not published, not
     * verified, never answered, in no daily quiz. Anything else is archived
     * instead, because answers and reports still point at it.
     *
     * The policy re-checks all of that, so a stale page or a hand-built request
     * cannot delete a question that has since been published or answered.
     */
    public function forceDestroy(Question $question): RedirectResponse
    {
        $this->authorize('forceDelete', $question);

        // Media goes with the model (InteractsWithMedia), options, set links and
        // abandoned serves cascade in the database.
        $question->delete();

        return back()->with('status', 'Question deleted permanently.');
    }

    /**
     * Permanent deletion for every ticked row - the bulk bar.
     *
     * The policy is asked per question, so ticking a published, verified or
     * answered question alongside the drafts skips it rather than deleting it;
     * the listing is told how many were left alone. Validated by hand for the
     * reason given on updateStatus().
     */
    public function bulkForceDestroy(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $questions = Question::query()
            ->withUsageFlags()
            ->whereIn('id', (array) $request->input('ids'))
            ->get();

        $deleted = [];

        foreach ($questions as $question) {
            if ($request->user()->cannot('forceDelete', $question)) {
                continue;
            }

            // One at a time rather than a whereIn()->delete(), so media goes
            // with each model exactly as the single Delete does.
            $question->delete();
            $deleted[] = $question->id;
        }

        return response()->json([
            'deleted' => $deleted,
            'refused' => $questions->count() - count($deleted),
        ]);
    }

    /**
     * "Edit selected…" - set the same fields on every ticked question.
     *
     * Only the fields sent under `changes` are touched; a key that is present
     * with null means "clear it" (any class, any level, no exam category), and
     * a key that is absent means "leave it". The rules - who may, which
     * questions are skipped and why, twins following - live in the Action.
     *
     * Answers JSON and flashes the same sentence, because the listing reloads
     * afterwards: class, subject and difficulty all show in the row, and
     * redrawing them in script would be a second copy of the Blade.
     */
    public function bulkUpdate(Request $request, BulkEditQuestions $edit): JsonResponse
    {
        $subjectId = $request->input('changes.subject_id');

        $validator = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'changes' => ['nullable', 'array'],
            'changes.grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')->where('is_active', true)],
            // Lists of the working category only: the selection came from its listing.
            'changes.subject_id' => ['sometimes', 'required', 'integer', Rule::exists('subjects', 'id')->where('is_active', true)
                ->where(fn ($q) => $q->whereIn('id', Subject::query()->inExamCategory(AdminCategory::id())->select('id')))],
            // Only with a subject, and only one of that subject's topics: a topic
            // set on its own would leave every question whose subject differs
            // filed under a topic it does not belong to.
            'changes.topic_id' => [
                'nullable', 'integer',
                Rule::prohibitedIf(! $request->has('changes.subject_id')),
                Rule::exists('topics', 'id')->where('subject_id', is_numeric($subjectId) ? (int) $subjectId : 0),
            ],
            'changes.difficulty' => ['sometimes', 'required', Rule::enum(Difficulty::class)],
            // Not offered: a question's subject, topic, level and sets are all its
            // category's, so moving categories is not a one-field change.
            'changes.exam_category_id' => ['prohibited'],
            'changes.level_id' => ['nullable', 'integer', Rule::exists('levels', 'id')
                ->where(fn ($q) => $q->whereIn('id', Level::query()->inExamCategory(AdminCategory::id())->select('id')))],
            'changes.is_premium' => ['sometimes', 'required', 'boolean'],
            'changes.is_general' => ['sometimes', 'required', 'boolean'],
            'changes.show_explanation' => ['sometimes', 'required', 'boolean'],
            'changes.year' => ['nullable', 'integer', 'min:1990', 'max:'.(date('Y') + 1)],
            'changes.source' => ['nullable', 'string', 'max:150'],
            'add_group_id' => ['nullable', 'integer', Rule::exists('question_groups', 'id')
                ->where(fn ($q) => $q->whereIn('id', QuestionGroup::query()->inExamCategory(AdminCategory::id())->select('id')))],
            'remove_group_id' => ['nullable', 'integer', 'exists:question_groups,id', 'different:add_group_id'],
        ], [
            'changes.topic_id.prohibited' => 'Choose the subject too when changing the topic.',
            'changes.topic_id.exists' => 'That topic does not belong to the chosen subject.',
            'remove_group_id.different' => 'Adding to and removing from the same set cancels out.',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        /** @var array<string, mixed> $changes */
        $changes = array_intersect_key(
            (array) $request->input('changes', []),
            array_flip(BulkEditQuestions::FIELDS),
        );

        // A new subject without a topic clears the old topic, which belonged
        // to the subject being replaced.
        if (array_key_exists('subject_id', $changes) && ! array_key_exists('topic_id', $changes)) {
            $changes['topic_id'] = null;
        }

        if (array_key_exists('source', $changes)) {
            $changes['source'] = Sanitizer::text(is_string($changes['source']) ? $changes['source'] : null) ?: null;
        }

        $addTo = $request->filled('add_group_id') ? QuestionGroup::query()->find($request->integer('add_group_id')) : null;
        $removeFrom = $request->filled('remove_group_id') ? QuestionGroup::query()->find($request->integer('remove_group_id')) : null;

        if ($changes === [] && $addTo === null && $removeFrom === null) {
            return response()->json(['message' => 'Tick at least one thing to change.'], 422);
        }

        /** @var list<int> $ids */
        $ids = array_map('intval', (array) $request->input('ids'));

        $result = $edit($request->user(), $ids, $changes, $addTo, $removeFrom);

        $message = $this->bulkEditSummary($result);
        session()->flash('status', $message);

        return response()->json([...$result, 'message' => $message]);
    }

    /** @param  array{updated: list<int>, twins: int, skipped: array<string, int>}  $result */
    private function bulkEditSummary(array $result): string
    {
        $parts = [count($result['updated']).' question(s) updated.'];

        if ($result['twins'] > 0) {
            $parts[] = "{$result['twins']} translation twin(s) moved with them.";
        }

        $reasons = [
            BulkEditQuestions::SKIP_NOT_ALLOWED => 'you may not edit them',
            BulkEditQuestions::SKIP_DAILY_QUIZ => 'they are in a daily quiz, which cannot hold premium or level-pinned questions',
            BulkEditQuestions::SKIP_GROUP_MEDIUM => 'their medium does not match the set',
        ];

        foreach ($result['skipped'] as $reason => $count) {
            $parts[] = "{$count} skipped: ".($reasons[$reason] ?? $reason).'.';
        }

        return implode(' ', $parts);
    }

    /**
     * Archive every ticked question - the bulk version of the row's archive.
     *
     * Admin-only like the single one (the `delete` ability), asked per
     * question. Archiving keeps answers and reports intact; it is the safe
     * removal for anything already used.
     */
    public function bulkArchive(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $questions = Question::query()->whereIn('id', (array) $request->input('ids'))->get();
        $archived = [];

        foreach ($questions as $question) {
            if ($request->user()->cannot('delete', $question)) {
                continue;
            }

            $question->archive();
            $archived[] = $question->id;
        }

        return response()->json([
            'archived' => $archived,
            'refused' => $questions->count() - count($archived),
        ]);
    }

    /**
     * Verify or un-verify many questions at once - the bulk bar.
     *
     * Same rules as the single tick, and the same answer shape per row, so the
     * listing repaints each one with the markup the page itself would draw.
     * Validated by hand for the reason given on updateStatus().
     */
    public function bulkVerify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'verified' => ['required', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $verifying = $request->boolean('verified');
        $questions = Question::query()->whereIn('id', (array) $request->input('ids'))->get();
        $rows = [];

        foreach ($questions as $question) {
            if ($request->user()->cannot('verify', $question)) {
                continue;
            }

            // Re-ticking an already verified question would overwrite who did it
            // first, which is the one fact this column exists to keep.
            if ($verifying !== $question->isVerified()) {
                $question->forceFill([
                    'verified_at' => $verifying ? now() : null,
                    'verified_by' => $verifying ? $request->user()->id : null,
                ])->save();
            }

            $question->load('verifier:id,name');

            $rows[] = [
                'id' => $question->id,
                'html' => view('admin.questions.partials.verified', ['question' => $question])->render(),
                'deletable' => $request->user()->can('forceDelete', $question),
            ];
        }

        return response()->json([
            'verified' => $verifying,
            'rows' => $rows,
            'refused' => $questions->count() - count($rows),
        ]);
    }

    /**
     * Tick or untick "verified" - somebody has read this question and checked
     * the answer key. A toggle, because a tick given by mistake has to be
     * takeable back without editing the question.
     *
     * Answers JSON to the listing's script so the row repaints in place, and
     * redirects back for the plain form, the same pattern as publishing.
     */
    /**
     * The row's "shown / hidden" switch for one question's explanation. The text
     * is kept either way; this only decides whether students are given it.
     */
    public function toggleExplanation(Question $question): RedirectResponse
    {
        $this->authorize('update', $question);

        $question->forceFill(['show_explanation' => ! $question->show_explanation])->save();

        return back()->with('status', $question->show_explanation
            ? "Explanation for question #{$question->id} will be shown."
            : "Explanation for question #{$question->id} is now hidden from students.");
    }

    public function verify(Request $request, Question $question): JsonResponse|RedirectResponse
    {
        $this->authorize('verify', $question);

        $verifying = ! $question->isVerified();

        $question->forceFill([
            'verified_at' => $verifying ? now() : null,
            'verified_by' => $verifying ? $request->user()->id : null,
        ])->save();

        if (! $request->expectsJson()) {
            return back()->with('status', $verifying ? 'Question marked as verified.' : 'Verification removed.');
        }

        $question->load('verifier:id,name');

        return response()->json([
            'verified' => $verifying,
            'html' => view('admin.questions.partials.verified', ['question' => $question])->render(),
            // Un-verifying can make a never-used question deletable, and
            // verifying always stops it being so - the row's Delete link follows.
            'deletable' => $request->user()->can('forceDelete', $question),
        ]);
    }

    /**
     * One question's options and correct answer, for the row the editor just
     * expanded. An HTML fragment rather than JSON, so the listing's script
     * only has to drop it in and every type is drawn by Blade in one place.
     *
     * A panel route, not an API one: the admin is session-authenticated
     * Blade, and there are no admin endpoints on `api/v1`.
     */
    public function details(Question $question): View
    {
        $this->authorize('viewAny', Question::class);

        return view('admin.questions.partials.details', [
            'question' => $question->load(['options', 'media']),
        ]);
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
     * Publish or unpublish any number of questions at once.
     *
     * Serves the row buttons AND the bulk bar, because "publish one" is just
     * "publish these ids" with one id - two endpoints would have been two places
     * to forget the authorisation check.
     *
     * Answers JSON so the listing can repaint the rows it changed instead of
     * reloading. A full page load to flip one chip loses the filters, the page
     * you were on and your scroll position, which is most of the cost of
     * publishing a batch by hand.
     *
     * `approved_by`/`approved_at` are stamped on publish exactly as the single
     * action did - the audit trail must not depend on which button was used.
     */
    public function updateStatus(Request $request): JsonResponse
    {
        /*
         * Validated by hand rather than with $request->validate().
         *
         * bootstrap/app.php renders exceptions as JSON only for `api/*`, so a
         * ValidationException thrown here would come back to fetch() as an HTML
         * redirect - and the script would have no message to show. This endpoint
         * is JSON-only, so it answers in JSON on the way out too.
         */
        $validator = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            // Only the two the listing offers. Archiving is a separate, heavier
            // action with its own confirmation, and draft is not something to
            // return a published question to in bulk.
            'status' => ['required', Rule::in([ContentStatus::Active->value, ContentStatus::Inactive->value])],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        /** @var array{ids: list<int>, status: string} $data */
        $data = $validator->validated();

        $status = ContentStatus::from($data['status']);
        $questions = Question::query()->whereIn('id', $data['ids'])->get();

        $updated = [];

        foreach ($questions as $question) {
            // Per question, not once for the batch: the policy takes the record,
            // and a future rule that varies by question must not be bypassed by
            // ticking a box.
            if ($request->user()->cannot('publish', $question)) {
                continue;
            }

            $question->forceFill($status === ContentStatus::Active
                ? [
                    'status' => ContentStatus::Active,
                    'approved_by' => $request->user()->id,
                    'approved_at' => now(),
                ]
                : ['status' => ContentStatus::Inactive])->save();

            $updated[] = $question->id;
        }

        return response()->json([
            'updated' => $updated,
            'status' => $status->value,
            'label' => $status->label(),
            // Said plainly rather than inferred from a count mismatch, so an
            // editor who cannot publish is told why nothing happened.
            'refused' => $questions->count() - count($updated),
        ]);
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

        // An any-medium question is ALREADY both languages. Pairing it would
        // retire a question the student never saw, which is the one thing
        // translation groups exist to prevent.
        if ($question->medium === null || $twin->medium === null) {
            return back()->withErrors([
                'question_id' => 'A question set to “Any medium” is already served in both languages, so it cannot have a translation.',
            ]);
        }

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
    /**
     * Sets, bucketed by the medium of question that may join them.
     *
     * An extra "any" bucket holds every set: a question with no language in it
     * fits a Malayalam passage and an English one equally, so nothing narrows it.
     *
     * @return array<string, array<int, string>>
     */
    private function groupsByMedium(?int $categoryId): array
    {
        $groups = QuestionGroup::query()->inExamCategory($categoryId)->ordered()->get();

        $label = fn (QuestionGroup $g): array => [$g->id => "{$g->name} · {$g->type->label()}"];

        $buckets = $groups
            ->groupBy(fn (QuestionGroup $g): string => $g->medium->value)
            ->map(fn ($set) => $set->mapWithKeys($label)->all())
            ->all();

        $buckets['any'] = $groups->mapWithKeys($label)->all();

        return $buckets;
    }

    /**
     * The lists a question form offers, all of one exam category's: a question's
     * subject, topic, level and sets must be its own category's (StoreQuestionRequest
     * refuses anything else).
     *
     * @return array<string, mixed>
     */
    private function formData(?int $categoryId): array
    {
        $categoryId ??= ExamCategory::defaultId();

        return [
            'formCategory' => $categoryId === null ? null : ExamCategory::query()->find($categoryId),
            'grades' => Grade::query()->active()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
            'subjects' => Subject::query()->inExamCategory($categoryId)->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'topics' => Topic::query()->inExamCategory($categoryId)->active()->ordered()->get()
                ->mapWithKeys(fn (Topic $t): array => [$t->id => $t->translate('name')])->all(),
            'examCategories' => ExamCategory::query()->active()->ordered()->get()
                ->mapWithKeys(fn (ExamCategory $c): array => [$c->id => $c->code])->all(),
            // Every set, grouped by medium so the form can offer only the ones
            // that match the question - a set and its questions share a language.
            'groupsByMedium' => $this->groupsByMedium($categoryId),
            // The level curve, lowest first. Titled where a level has one, because
            // "Level 3 · Bright" is what an editor recognises.
            'levels' => Level::query()->inExamCategory($categoryId)->orderBy('level_number')->get()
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
            'verifiedOptions' => ['yes' => 'Verified', 'no' => 'Not verified'],
            'explanationOptions' => ['shown' => 'Written, shown', 'hidden' => 'Written, hidden', 'none' => 'Not written'],
            'explanationsOn' => AppSettings::showAnswerExplanations(),
        ];
    }
}
