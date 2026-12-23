<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\AssertAnswerAllowance;
use App\Actions\ServeGroupQuestions;
use App\Enums\QuestionGroupType;
use App\Http\Resources\QuestionGroupDetailResource;
use App\Http\Resources\QuestionGroupResource;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Services\Groups\GroupLeaderboard;
use App\Services\Groups\GroupSets;
use App\Support\CurrentStudent;
use App\Support\CurrentSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Curated sets of questions with something to read or watch first.
 *
 * These sit beside the feed, not in front of it. The feed is still the product -
 * one question at a time, forever. A group is for the content the feed cannot
 * express: a comprehension passage, or a video, whose questions only make sense
 * after it.
 *
 * Answering happens through `POST /answers` exactly as it does for the feed, so
 * points, the attempt-decay ladder, streaks and every leaderboard are the same
 * here as anywhere else. There is no attempt record: a special day's report and
 * board are read back from those same answers.
 *
 * @group Question groups
 */
final class QuestionGroupController extends BaseController
{
    /**
     * The groups running right now for this student.
     *
     * Narrowed by the same rules as the bank: their own medium, their class and
     * every class below it, plus groups pitched at no class at all. Only groups
     * that are active and inside their scheduled window are listed.
     *
     * `?featured=1` narrows further to the ones promoted to the home screen. The
     * home screen asks for those; the quizzes screen asks for everything. Both
     * read the same endpoint, because "which sets can this child open" has one
     * answer and only the slice differs.
     *
     * `?subject_id=` and `?type=` narrow it for the subject-wise view. The
     * subject comes back on every set (`subject: {id, name}`), so a screen can
     * also group the unfiltered list by subject without a second call.
     *
     * An empty list is the normal answer, not an error - most of the time there
     * is nothing running and the home screen simply has no section for it.
     */
    public function index(Request $request, GroupSets $sets): JsonResponse
    {
        $student = CurrentStudent::from($request);

        $validated = $request->validate([
            'featured' => ['nullable', 'boolean'],
            'subject_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(QuestionGroupType::class)],
        ]);

        $groups = QuestionGroup::query()
            ->live()
            ->when(
                (bool) ($validated['featured'] ?? false),
                fn ($q) => $q->where('is_featured', true),
            )
            ->when(
                $validated['subject_id'] ?? null,
                fn ($q, $id) => $q->where('subject_id', (int) $id),
            )
            ->when(
                $validated['type'] ?? null,
                fn ($q, $type) => $q->where('type', $type),
            )
            ->inExamCategory($student->exam_category_id)
            ->where('medium', $student->medium_preference)
            // No class limit in a category without classes (PSC, CAT).
            ->when($student->classLimit() !== null, fn ($q) => $q->forGradeUpTo($student->classLimit()))
            ->withCount('questions')
            ->with(['media', 'subject'])
            ->ordered()
            ->get()
            // A group with nothing in it is a half-finished admin edit, not
            // something to put on a child's home screen.
            ->filter(fn (QuestionGroup $group): bool => $group->questions_count > 0)
            ->values();

        $progress = $sets->progressFor($student, $groups->pluck('id')->map(intval(...))->all());

        return $this->ok($groups->map(
            fn (QuestionGroup $group): QuestionGroupResource => new QuestionGroupResource($group, $progress),
        ));
    }

    /**
     * One group: what to read or watch, and the questions still to answer.
     *
     * Opening a group reserves its questions, the same way the feed reserves the
     * one it hands out - that is what makes `POST /answers` accept them. Questions
     * this student has already answered correctly are absent: retirement is
     * permanent, and a second visit to a passage must not undo it.
     *
     * The payload contains no `is_correct` and no `explanation`, because the
     * questions go through FeedQuestionResource, which has no such fields.
     *
     * `?sets=1` plays a special day (type `quiz`) five questions at a time:
     * `questions` holds only what is left of the current set, and `sets`,
     * `report` and `certificate` say where the child stands. The next set opens
     * when every question of this one is answered, right or wrong; when all are,
     * the certificate is earned and `questions` offers the ones still wrong.
     * Asked for rather than automatic, because apps already released walk the
     * whole list and would stop after five. Ignored for the other types.
     */
    public function show(Request $request, QuestionGroup $questionGroup, ServeGroupQuestions $serve, AssertAnswerAllowance $allowance, GroupSets $groupSets): JsonResponse
    {
        $student = CurrentStudent::from($request);

        $this->assertVisible($student, $questionGroup);

        // After the visibility check, so a locked group this child could not
        // see anyway is still a 404 rather than an advert for a plan.
        CurrentSubscription::assert($student, $questionGroup->type->feature());

        // Opening a set serves (reserves) its questions, so a lapsed family whose
        // allowance is spent is stopped here, as the feed stops them.
        $allowance($student);

        $sets = $request->boolean('sets') && $questionGroup->type->hasSets()
            ? $groupSets->for($student, $questionGroup)
            : null;

        return $this->ok(new QuestionGroupDetailResource(
            $questionGroup,
            $sets === null
                ? $serve($student, $questionGroup)
                : $serve->only($student, $questionGroup, $sets['next_question_ids']),
            $serve->progress($student, $questionGroup),
            $sets,
        ));
    }

    /**
     * A special day's own leaderboard: the best children in this one set.
     *
     * Each question counts once, at the most points it ever earned. `my_rank` is
     * the child asking (null until they score), and `me` their own row when it is
     * below the places listed. Only type `quiz` has a board; the others answer 404.
     */
    public function leaderboard(Request $request, QuestionGroup $questionGroup, GroupLeaderboard $board): JsonResponse
    {
        $student = CurrentStudent::from($request);

        abort_unless($questionGroup->type->hasSets(), 404);
        $this->assertVisible($student, $questionGroup);
        CurrentSubscription::assert($student, $questionGroup->type->feature());

        return $this->ok($board->for($student, $questionGroup));
    }

    /**
     * The same gate as the listing, re-applied. Without it a class-2 child could
     * open a class-9 passage by guessing an id, and an expired group would stay
     * playable for anyone who kept the link.
     *
     * 404 rather than 403: which groups exist for other children is not this
     * one's business.
     */
    private function assertVisible(Student $student, QuestionGroup $group): void
    {
        abort_unless(QuestionGroup::query()
            ->live()
            ->whereKey($group->id)
            ->inExamCategory($student->exam_category_id)
            ->where('medium', $student->medium_preference)
            ->when($student->classLimit() !== null, fn ($q) => $q->forGradeUpTo($student->classLimit()))
            ->exists(), 404);
    }
}
