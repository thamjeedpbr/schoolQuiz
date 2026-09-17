<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DailyQuiz;
use App\Models\DailyQuizAnswer;
use App\Models\Question;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Today's daily quiz as one student sees it: how far through they are, what
 * they have earned, and - when `$remaining` is given - the questions still to
 * answer, in order.
 *
 * The questions go through FeedQuestionResource, so the answers cannot leak
 * here any more than they can from the feed.
 *
 * @property DailyQuiz $resource
 */
final class DailyQuizResource extends BaseApiResource
{
    /**
     * @param  Collection<int, DailyQuizAnswer>  $answers  this student's answers to this quiz
     * @param  Collection<int, Question>|null  $remaining
     */
    public function __construct(
        DailyQuiz $resource,
        private readonly int $total,
        private readonly Collection $answers,
        private readonly ?Collection $remaining = null,
    ) {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $answered = $this->answers->count();

        $data = [
            'id' => $this->resource->id,
            'date' => $this->resource->date->toDateString(),
            'total' => $this->total,
            'answered' => $answered,
            'correct' => $this->answers->where('is_correct', true)->count(),
            'points_earned' => (int) $this->answers->sum('points_awarded'),
            'points_multiplier' => (int) config('quiz.daily_quiz.points_multiplier'),
            'is_complete' => $this->total > 0 && $answered >= $this->total,
            // When tomorrow's set opens - the same boundary as every other
            // "today" in the system (PeriodKey).
            'next_quiz_at' => CarbonImmutable::parse($this->resource->date)->addDay()->startOfDay()->toIso8601String(),
        ];

        if ($this->remaining !== null) {
            $data['questions'] = FeedQuestionResource::collection($this->remaining);
        }

        return $data;
    }
}
