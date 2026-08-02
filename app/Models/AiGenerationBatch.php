<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiBatchStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One "Generate" click: what was asked for, what the model wrote (as JSON
 * drafts - not questions yet), and what a human eventually confirmed into the
 * bank. Kept forever: it is the audit trail of AI-written content.
 *
 * A draft entry is the exact attributes array SaveQuestion::create() accepts,
 * plus bookkeeping the preview needs:
 *
 *   key       stable id within the batch, what the confirm form ticks
 *   pair      shared by the two language versions of one question; becomes a
 *             translation_group_id on confirm
 *   problem   why this draft is pre-unticked (validation error, duplicate),
 *             null when it is fine
 *
 * @property AiBatchStatus $status
 * @property int $count
 * @property list<string> $mediums
 * @property string $type
 * @property string $difficulty
 * @property int|null $grade_id
 * @property int $subject_id
 * @property int|null $topic_id
 * @property int|null $exam_category_id
 * @property int|null $year
 * @property string|null $source
 * @property string|null $instructions
 * @property list<array<string, mixed>>|null $drafts
 * @property string|null $error
 * @property int|null $prompt_tokens
 * @property int|null $completion_tokens
 * @property list<int>|null $confirmed_question_ids
 */
final class AiGenerationBatch extends BaseModel
{
    protected $fillable = [
        'ai_model_id', 'requested_by', 'status', 'count', 'mediums', 'type',
        'difficulty', 'grade_id', 'subject_id', 'topic_id', 'exam_category_id',
        'year', 'source', 'instructions', 'drafts', 'error',
        'prompt_tokens', 'completion_tokens', 'confirmed_question_ids',
    ];

    protected function casts(): array
    {
        return [
            'status' => AiBatchStatus::class,
            'count' => 'integer',
            'mediums' => 'array',
            'year' => 'integer',
            'drafts' => 'array',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'confirmed_question_ids' => 'array',
        ];
    }

    /** @return BelongsTo<AiModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<Topic, $this> */
    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }

    public function totalTokens(): int
    {
        return ($this->prompt_tokens ?? 0) + ($this->completion_tokens ?? 0);
    }
}
