<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's activity on one day, for one subject - plus a subject_id = 0 row
 * holding that day's combined total.
 *
 * Every leaderboard in the system aggregates this table and nothing else, which is
 * why the student's school, district, class and exam category are copied onto each
 * row: it turns every ranking scope into a single-table GROUP BY.
 *
 * @property int $points
 * @property int $answered
 * @property int $correct
 * @property int $wrong
 * @property \Carbon\CarbonImmutable $stat_date
 */
final class DailyUserStat extends BaseModel
{
    protected $table = 'daily_student_stats';

    protected $fillable = [
        'student_id', 'stat_date', 'subject_id',
        'points', 'answered', 'correct', 'wrong', 'time_spent_ms',
        'student_grade_id', 'exam_category_id', 'school_id',
        'sub_district_id', 'district_id', 'state_id',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'points' => 'integer',
            'answered' => 'integer',
            'correct' => 'integer',
            'wrong' => 'integer',
            'time_spent_ms' => 'integer',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
