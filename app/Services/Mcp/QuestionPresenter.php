<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\ContentStatus;
use App\Models\Question;
use App\Models\QuestionOption;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * How a question reads to an assistant. This is the ADMIN view - answer key and
 * explanation included - and is only ever sent to a signed-in panel user's
 * connection, never to the student API.
 */
final class QuestionPresenter
{
    public const RELATIONS = ['grade', 'subject', 'topic', 'examCategory', 'level', 'options', 'groups:question_groups.id,question_groups.name', 'verifier:id,name', 'creator:id,name', 'approver:id,name', 'media'];

    /** @return array<string, mixed> */
    public static function summary(Question $question): array
    {
        return [
            'id' => $question->id,
            'body' => $question->body,
            'medium' => $question->medium->value ?? 'any',
            'grade' => self::label($question->grade, 'name'),
            'subject' => self::label($question->subject, 'name'),
            'type' => $question->type->value,
            'difficulty' => $question->difficulty->value,
            'status' => $question->status->value,
            'verified' => $question->isVerified(),
            'is_new' => self::isNew($question),
            'created_at' => self::date($question->created_at),
            'updated_at' => self::date($question->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function full(Question $question): array
    {
        return [
            'id' => $question->id,
            'body' => $question->body,
            'medium' => $question->medium->value ?? 'any',
            'type' => $question->type->value,
            'difficulty' => $question->difficulty->value,
            'grade' => self::ref($question->grade, 'name'),
            'subject' => self::ref($question->subject, 'name'),
            'topic' => self::ref($question->topic, 'name'),
            'exam_category' => self::ref($question->examCategory, 'name'),
            'level' => $question->level === null ? null : ['id' => $question->level->id, 'level_number' => $question->level->level_number],
            'options' => $question->options->map(fn (QuestionOption $o): array => [
                'body' => $o->body,
                'is_correct' => (bool) $o->is_correct,
                'order' => $o->order,
            ])->values()->all(),
            'payload' => $question->payload,
            'explanation' => $question->explanation,
            'show_explanation' => (bool) $question->show_explanation,
            'points' => $question->points,
            'status' => $question->status->value,
            'verified' => $question->isVerified(),
            'verified_by' => $question->verifier?->name,
            'verified_at' => self::date($question->verified_at),
            'published_by' => $question->approver?->name,
            'published_at' => self::date($question->approved_at),
            'first_live_at' => self::date($question->first_live_at),
            'is_new' => self::isNew($question),
            'new_until' => self::isNew($question)
                ? self::date($question->first_live_at?->addDays((int) config('quiz.feed.new_question_days')))
                : null,
            'created_by' => $question->creator?->name,
            'created_at' => self::date($question->created_at),
            'updated_at' => self::date($question->updated_at),
            'is_premium' => (bool) $question->is_premium,
            'is_general' => (bool) $question->is_general,
            'year' => $question->year,
            'source' => $question->source,
            'tags' => $question->tags,
            'groups' => $question->groups->map(fn (Model $g): array => ['id' => $g->getKey(), 'name' => $g->getAttribute('name')])->values()->all(),
            'translation_group_id' => $question->translation_group_id,
            'has_image' => $question->imageUrl() !== null,
            // A new picture gets a new address, so a change can be seen here.
            'image_url' => $question->imageUrl(),
            'edit_url' => route('admin.questions.edit', $question),
        ];
    }

    /** A question first live after this moment still counts as new. */
    public static function newSince(): CarbonImmutable
    {
        return CarbonImmutable::now()->subDays((int) config('quiz.feed.new_question_days'));
    }

    /**
     * New for students in general. For one child it also has to be newer than
     * their account (Question::isNewTo).
     */
    private static function isNew(Question $question): bool
    {
        return $question->status === ContentStatus::Active
            && $question->isVerified()
            && $question->first_live_at !== null
            && $question->first_live_at->greaterThan(self::newSince());
    }

    /**
     * A timestamp as the assistant reads it: ISO 8601 with the India offset
     * (the app's clock, docs/timezone.md), e.g. 2026-12-21T14:05:00+05:30.
     */
    public static function date(?CarbonInterface $at): ?string
    {
        return $at?->toIso8601String();
    }

    /**
     * created_at / updated_at of any row, for list_lookups and the other tools.
     *
     * @return array{created_at: string|null, updated_at: string|null}
     */
    public static function stamps(Model $model): array
    {
        $created = $model->getAttribute('created_at');
        $updated = $model->getAttribute('updated_at');

        return [
            'created_at' => self::date($created instanceof CarbonInterface ? $created : null),
            'updated_at' => self::date($updated instanceof CarbonInterface ? $updated : null),
        ];
    }

    /** "English / മലയാളം" for a translatable column, whichever halves exist. */
    public static function label(?Model $model, string $field): ?string
    {
        if ($model === null) {
            return null;
        }

        $value = $model->getAttribute($field);

        if (! is_array($value)) {
            return is_scalar($value) ? (string) $value : null;
        }

        $parts = array_values(array_unique(array_filter([$value['en'] ?? null, $value['ml'] ?? null])));

        return $parts === [] ? null : implode(' / ', $parts);
    }

    /** @return array{id: mixed, name: string|null}|null */
    public static function ref(?Model $model, string $field): ?array
    {
        return $model === null ? null : ['id' => $model->getKey(), 'name' => self::label($model, $field)];
    }
}
