<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Changes the same fields on many questions at once - the "Edit selected…"
 * panel on the question bank.
 *
 * Only the keys present in $changes are touched; everything else about each
 * question stays as it was. A question that may not take a change is skipped
 * and counted under a reason, never half-edited: one rule refusing one field
 * leaves the whole question alone, so an editor never has to work out which
 * half of their edit landed.
 *
 * Translation twins follow for the fields that describe WHERE a question sits
 * (class, subject, topic, difficulty, level, exam category). The Malayalam and
 * English versions are one question to a student - answering one retires the
 * other - so letting them drift into different classes or levels would serve
 * one child a question whose twin their sibling can never see.
 */
final class BulkEditQuestions
{
    /** The fields a bulk edit may set. Medium, type, points and answers are deliberately absent. */
    public const FIELDS = [
        'grade_id', 'subject_id', 'topic_id', 'difficulty', 'exam_category_id',
        'level_id', 'is_premium', 'is_general', 'show_explanation', 'year', 'source',
    ];

    /** The subset a translation twin takes along with the question it mirrors. */
    public const TWIN_FIELDS = [
        'grade_id', 'subject_id', 'topic_id', 'difficulty', 'exam_category_id', 'level_id',
    ];

    public const SKIP_NOT_ALLOWED = 'not_allowed';

    public const SKIP_DAILY_QUIZ = 'daily_quiz';

    public const SKIP_GROUP_MEDIUM = 'group_medium';

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $changes  column => value, only for the fields being changed
     * @return array{updated: list<int>, twins: int, skipped: array<string, int>}
     */
    public function __invoke(
        User $user,
        array $ids,
        array $changes,
        ?QuestionGroup $addTo = null,
        ?QuestionGroup $removeFrom = null,
    ): array {
        $changes = array_intersect_key($changes, array_flip(self::FIELDS));

        $questions = Question::query()->withUsageFlags()->whereIn('id', $ids)->get();

        $updated = [];
        $twins = 0;
        $skipped = [];

        DB::transaction(function () use ($user, $questions, $changes, $addTo, $removeFrom, &$updated, &$twins, &$skipped): void {
            foreach ($questions as $question) {
                $reason = $this->refusal($user, $question, $changes, $addTo);

                if ($reason !== null) {
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;

                    continue;
                }

                if ($changes !== []) {
                    $question->forceFill($changes)->save();
                }

                if ($addTo !== null) {
                    $this->addToGroup($question, $addTo);
                }

                if ($removeFrom !== null) {
                    $question->groups()->detach($removeFrom->id);
                }

                $updated[] = $question->id;
            }

            // Every ticked id is excluded, not only the updated ones: a ticked
            // twin that was refused stays refused rather than getting half the
            // edit through the back door.
            $twins = $this->followTwins($user, $questions->whereIn('id', $updated), $changes, $questions->modelKeys());
        });

        return ['updated' => $updated, 'twins' => $twins, 'skipped' => $skipped];
    }

    /**
     * Why this question may not take the edit, or null if it may.
     *
     * @param  array<string, mixed>  $changes
     */
    private function refusal(User $user, Question $question, array $changes, ?QuestionGroup $addTo): ?string
    {
        if ($user->cannot('update', $question)) {
            return self::SKIP_NOT_ALLOWED;
        }

        // A daily quiz is the same set for every child in a class, so it holds
        // no premium and no level-pinned questions - either would make it differ
        // between children. Giving one of its questions either is refused rather
        // than quietly changing what today's quiz means.
        if ($this->inDailyQuiz($question) && $this->wouldNarrow($changes)) {
            return self::SKIP_DAILY_QUIZ;
        }

        // A set and its questions share a language. An any-medium question fits
        // either, the same rule the single form applies.
        if ($addTo !== null && $question->medium !== null && $question->medium !== $addTo->medium) {
            return self::SKIP_GROUP_MEDIUM;
        }

        return null;
    }

    /** @param  array<string, mixed>  $changes */
    private function wouldNarrow(array $changes): bool
    {
        return (array_key_exists('level_id', $changes) && $changes['level_id'] !== null)
            || (array_key_exists('is_premium', $changes) && (bool) $changes['is_premium']);
    }

    private function inDailyQuiz(Question $question): bool
    {
        $flag = $question->getAttributes()['in_daily_quiz'] ?? null;

        return $flag !== null
            ? (bool) $flag
            : DB::table('daily_quiz_question')->where('question_id', $question->id)->exists();
    }

    /** Appended at the end of the set, so the order the editor already arranged stands. */
    private function addToGroup(Question $question, QuestionGroup $group): void
    {
        $exists = DB::table('question_group_question')
            ->where('question_group_id', $group->id)
            ->where('question_id', $question->id)
            ->exists();

        if ($exists) {
            return;
        }

        $next = (int) DB::table('question_group_question')
            ->where('question_group_id', $group->id)
            ->max('order') + 1;

        $question->groups()->attach($group->id, ['order' => $next]);
    }

    /**
     * Applies the placement fields to the twins of the questions just edited,
     * unless they were themselves ticked (they already have the edit) or may
     * not take it. Returns how many twins changed.
     *
     * @param  Collection<int, Question>  $edited
     * @param  array<string, mixed>  $changes
     * @param  array<int, int|string>  $ticked
     */
    private function followTwins(User $user, Collection $edited, array $changes, array $ticked): int
    {
        $shared = array_intersect_key($changes, array_flip(self::TWIN_FIELDS));
        $groups = $edited->pluck('translation_group_id')->filter()->unique()->values();

        if ($shared === [] || $groups->isEmpty()) {
            return 0;
        }

        $twins = Question::query()
            ->withUsageFlags()
            ->whereIn('translation_group_id', $groups)
            ->whereNotIn('id', $ticked)
            ->get();

        $count = 0;

        foreach ($twins as $twin) {
            if ($this->refusal($user, $twin, $shared, null) !== null) {
                continue;
            }

            $twin->forceFill($shared)->save();
            $count++;
        }

        return $count;
    }
}
