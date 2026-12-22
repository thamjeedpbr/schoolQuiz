<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Medium;
use App\Support\PeriodKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One day's fixed set of questions for one class and medium.
 *
 * The one deliberate exception to "there are no quizzes" - see
 * docs/daily-quiz.md. Built on first request by ResolveDailyQuiz and never
 * changed afterwards, so every child in the class answers the same questions.
 *
 * @property int $id
 * @property CarbonImmutable $date
 * @property int $grade_id
 * @property Medium $medium
 * @property-read Collection<int, Question> $questions
 */
final class DailyQuiz extends BaseModel
{
    protected $fillable = ['date', 'exam_category_id', 'grade_id', 'medium'];

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
            'medium' => Medium::class,
        ];
    }

    protected static function booted(): void
    {
        // The unique key's copy of the class: 0 for a category without classes,
        // because MySQL unique indexes do not deduplicate NULLs.
        self::saving(function (DailyQuiz $quiz): void {
            $quiz->setAttribute('grade_key', $quiz->getAttribute('grade_id') ?? 0);
        });
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsToMany<Question, $this> */
    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'daily_quiz_question')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /** @return HasMany<DailyQuizAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(DailyQuizAnswer::class);
    }

    /**
     * When tomorrow's set opens: midnight India time, the same boundary as every
     * other "today" (PeriodKey). Every countdown reads this.
     */
    public function nextOpensAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->date)->addDay()->startOfDay();
    }

    /** Whether this is still the set being played - yesterday's is closed. */
    public function isOpen(): bool
    {
        return $this->date->toDateString() === PeriodKey::day();
    }
}
