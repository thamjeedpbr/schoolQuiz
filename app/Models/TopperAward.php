<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A permanent record of who won a board when a period closed.
 *
 * Leaderboard rows are rebuilt freely; these are not. "March's district topper in
 * Maths" has to stay correct forever, so it is written once and left alone.
 *
 * @property RankScope $scope
 * @property RankPeriod $period
 */
final class TopperAward extends BaseModel
{
    protected $fillable = [
        'scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id',
        'period', 'period_key', 'student_id', 'rank', 'points', 'badge_id', 'awarded_at',
    ];

    protected function casts(): array
    {
        return [
            'scope' => RankScope::class,
            'period' => RankPeriod::class,
            'rank' => 'integer',
            'points' => 'integer',
            'awarded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Badge, $this> */
    public function badge(): BelongsTo
    {
        return $this->belongsTo(Badge::class);
    }
}
