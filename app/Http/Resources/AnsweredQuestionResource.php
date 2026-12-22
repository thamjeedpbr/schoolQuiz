<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Badge;
use App\Models\Student;
use App\Services\Levels\LevelLadder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The answer response - the only place a student ever sees the correct answer and
 * the explanation, and only after they have committed their own answer.
 *
 * `scored` tells the app whether this answer counted towards the leaderboards; a
 * retried question or one past the daily cap still teaches, but earns no points.
 */
final class AnsweredQuestionResource extends BaseApiResource
{
    /**
     * @param  array<string, mixed>  $correctAnswer
     */
    /**
     * @param  array<string, mixed>  $correctAnswer
     * @param  Collection<int, Badge>  $badgesEarned
     */
    public function __construct(
        mixed $resource,
        private readonly array $correctAnswer,
        private readonly ?string $explanation,
        private readonly ?string $nextReviewAt,
        private readonly int $streak,
        private readonly bool $levelUp = false,
        private readonly ?Collection $badgesEarned = null,
        private readonly bool $isRevision = false,
    ) {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'question_id' => $this->resource->question_id,
            'is_correct' => $this->resource->is_correct,
            'your_answer' => $this->resource->answer,
            'correct_answer' => $this->correctAnswer,
            // Null when there is none, when the question hides it, or when
            // explanations are switched off under Settings.
            'explanation' => $this->explanation,

            'points_awarded' => $this->resource->points_awarded,
            // XP moves the level, points the leaderboards. A wrong answer earns a
            // little too, and a new question right first time earns extra.
            'xp_awarded' => $this->resource->xp_awarded,
            // Which try this was. A correct answer scores on any attempt, but the
            // value decays - the app can show "2nd try - 60% points".
            'attempt' => $this->resource->attempt_number,
            // False when the daily scoring cap has been reached, and always for
            // revision.
            'scored' => $this->resource->is_scored,

            // Practice on a question already retired, handed back because the
            // bank ran dry. Nothing was recorded and nothing was earned; the app
            // should say so rather than show a silent zero.
            'is_revision' => $this->isRevision,
            'time_taken_ms' => $this->resource->time_taken_ms,

            'streak_correct' => $this->streak,
            // Set when the question will come back for another try.
            'next_review_at' => $this->nextReviewAt,

            // Things for the app to celebrate right away.
            'level_up' => $this->levelUp,
            // The level just reached, so the app can say "Level 2 complete,
            // welcome to Level 3" without a second request. Null unless
            // `level_up` - the lookup only runs on the rare answer that needs it.
            'level' => $this->levelUp ? $this->reachedLevel() : null,
            'badges_earned' => BadgeResource::collection($this->badgesEarned ?? collect()),
        ];
    }

    /** @return array{number: int, title: string|null}|null */
    private function reachedLevel(): ?array
    {
        $student = Student::query()->find($this->resource->student_id);

        if ($student === null) {
            return null;
        }

        return [
            'number' => $student->level,
            'title' => LevelLadder::for($student->exam_category_id)->titleOf($student->level),
        ];
    }
}
