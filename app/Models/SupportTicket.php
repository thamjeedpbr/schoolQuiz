<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupportCategory;
use App\Enums\SupportTicketStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One help desk conversation, opened by a student. See docs/help-desk.md.
 *
 * @property int $id
 * @property int $student_id
 * @property int $user_id
 * @property SupportCategory $category
 * @property SupportTicketStatus $status
 * @property int|null $question_id
 * @property int|null $subject_id
 * @property int|null $level_id
 * @property int|null $grade_id
 * @property int|null $student_level
 * @property string|null $last_message_preview
 * @property CarbonImmutable|null $last_message_at
 * @property bool $unread_by_student
 * @property bool $unread_by_admin
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable $created_at
 */
final class SupportTicket extends BaseModel
{
    protected $fillable = [
        'student_id', 'user_id', 'category', 'status',
        'question_id', 'subject_id', 'level_id', 'grade_id', 'student_level',
        'last_message_preview', 'last_message_at', 'unread_by_student', 'unread_by_admin',
        'resolved_at', 'closed_at',
    ];

    /** The column defaults, so a freshly created ticket has them in memory too. */
    protected $attributes = [
        'status' => 'new',
        'unread_by_student' => false,
        'unread_by_admin' => true,
    ];

    protected function casts(): array
    {
        return [
            'category' => SupportCategory::class,
            'status' => SupportTicketStatus::class,
            'student_level' => 'integer',
            'last_message_at' => 'datetime',
            'unread_by_student' => 'boolean',
            'unread_by_admin' => 'boolean',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Question, $this> */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<Level, $this> */
    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return HasMany<SupportMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->orderBy('id');
    }
}
