<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A materialised board position. Rebuilt on a schedule, never computed per request.
 *
 * @property RankScope $scope
 * @property RankPeriod $period
 * @property int $rank
 * @property int $points
 * @property int $scope_id
 * @property string $period_key
 * @property \Illuminate\Support\Carbon|null $computed_at
 */
final class LeaderboardEntry extends BaseModel
{
    public $timestamps = false;

    protected $fillable = [
        'scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id',
        'period', 'period_key', 'student_id',
        'points', 'answered', 'correct', 'accuracy', 'rank', 'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'scope' => RankScope::class,
            'period' => RankPeriod::class,
            'scope_id' => 'integer',
            'exam_category_id' => 'integer',
            'subject_id' => 'integer',
            'grade_id' => 'integer',
            'points' => 'integer',
            'answered' => 'integer',
            'correct' => 'integer',
            'accuracy' => 'decimal:2',
            'rank' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * One board. Every "not applicable" filter is 0, never null.
     *
     * @param  Builder<LeaderboardEntry>  $query
     * @return Builder<LeaderboardEntry>
     */
    public function scopeBoard(
        Builder $query,
        RankScope $scope,
        RankPeriod $period,
        string $periodKey,
        int $scopeId = 0,
        int $examCategoryId = 0,
        int $subjectId = 0,
        int $gradeId = 0,
    ): Builder {
        return $query
            ->where('scope', $scope)
            ->where('scope_id', $scopeId)
            ->where('exam_category_id', $examCategoryId)
            ->where('subject_id', $subjectId)
            ->where('grade_id', $gradeId)
            ->where('period', $period)
            ->where('period_key', $periodKey);
    }
}
