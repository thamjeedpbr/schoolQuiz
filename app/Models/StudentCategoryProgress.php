<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's progress in an exam category they are not on right now - parked
 * by SwitchCategoryProgress, loaded back when they return. The category they are
 * on keeps its progress on `students` itself.
 *
 * @property int $student_id
 * @property int $exam_category_id
 * @property int $points_total
 * @property int $xp_total
 * @property int $level
 */
final class StudentCategoryProgress extends BaseModel
{
    protected $table = 'student_category_progress';

    /** The counters that belong to a category, in the same columns as on `students`. */
    public const COUNTERS = [
        'points_total', 'xp_total', 'level', 'streak_current', 'streak_best', 'last_activity_date',
        'total_answered', 'total_correct', 'total_wrong', 'accuracy', 'total_time_ms',
    ];

    /** What a category the student has never been on starts from. */
    public const FRESH = [
        'points_total' => 0, 'xp_total' => 0, 'level' => 1, 'streak_current' => 0, 'streak_best' => 0,
        'last_activity_date' => null, 'total_answered' => 0, 'total_correct' => 0,
        'total_wrong' => 0, 'accuracy' => 0, 'total_time_ms' => 0,
    ];

    protected $fillable = ['student_id', 'exam_category_id', ...self::COUNTERS];

    protected function casts(): array
    {
        return [
            'points_total' => 'integer',
            'xp_total' => 'integer',
            'level' => 'integer',
            'streak_current' => 'integer',
            'streak_best' => 'integer',
            'last_activity_date' => 'date',
            'total_answered' => 'integer',
            'total_correct' => 'integer',
            'total_wrong' => 'integer',
            'total_time_ms' => 'integer',
            'accuracy' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }
}
