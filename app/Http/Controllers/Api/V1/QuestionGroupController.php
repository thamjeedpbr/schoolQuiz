<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\AssertAnswerAllowance;
use App\Actions\ServeGroupQuestions;
use App\Enums\QuestionGroupType;
use App\Http\Resources\QuestionGroupDetailResource;
use App\Http\Resources\QuestionGroupResource;
use App\Models\QuestionGroup;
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
 * here as anywhere else. There is no group score and no attempt record.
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
    public function index(Request $request): JsonResponse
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

        return $this->ok(QuestionGroupResource::collection($groups));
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
     */
    public function show(Request $request, QuestionGroup $questionGroup, ServeGroupQuestions $serve, AssertAnswerAllowance $allowance): JsonResponse
    {
        $student = CurrentStudent::from($request);

        // The same gate as the listing, re-applied. Without it a class-2 child
        // could open a class-9 passage by guessing an id, and an expired group
        // would stay playable for anyone who kept the link.
        //
        // 404 rather than 403: which groups exist for other children is not
        // this one's business.
        $visible = QuestionGroup::query()
            ->live()
            ->whereKey($questionGroup->id)
            ->inExamCategory($student->exam_category_id)
            ->where('medium', $student->medium_preference)
            ->when($student->classLimit() !== null, fn ($q) => $q->forGradeUpTo($student->classLimit()))
            ->exists();

        abort_unless($visible, 404);

        // After the visibility check, so a locked group this child could not
        // see anyway is still a 404 rather than an advert for a plan.
        CurrentSubscription::assert($request->user(), $questionGroup->type->feature());

        // Opening a set serves (reserves) its questions, so a lapsed family whose
        // allowance is spent is stopped here, as the feed stops them.
        $allowance($student);

        return $this->ok(new QuestionGroupDetailResource(
            $questionGroup,
            $serve($student, $questionGroup),
            $serve->progress($student, $questionGroup),
        ));
    }
}
