<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Question;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates or updates a question together with its options, in one transaction, so
 * a question can never be left with a half-written answer key.
 *
 * Options are replaced wholesale rather than merged: a partial update would make
 * "which option is correct" ambiguous.
 */
final class SaveQuestion
{
    /** @param array<string, mixed> $data */
    public function create(array $data, ?int $creatorId = null): Question
    {
        return DB::transaction(function () use ($data, $creatorId): Question {
            $question = Question::query()->create([
                ...$this->attributes($data),
                'created_by' => $creatorId,
            ]);

            $this->syncOptions($question, $data['options'] ?? null);
            $this->linkTranslation($question, $data);

            // fresh() rather than load(): the insert does not return database
            // defaults such as `status`, and strict mode rightly refuses to guess.
            return $question->fresh(['options']);
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Question $question, array $data): Question
    {
        return DB::transaction(function () use ($question, $data): Question {
            $question->update($this->attributes($data));

            if (array_key_exists('options', $data)) {
                $this->syncOptions($question, $data['options']);
            }

            $this->linkTranslation($question, $data);

            return $question->fresh(['options']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'medium', 'translation_group_id',
            'grade_id', 'subject_id', 'topic_id', 'exam_category_id', 'level_id',
            'type', 'difficulty', 'body', 'payload', 'explanation', 'show_explanation',
            'points', 'status', 'is_premium', 'is_general', 'year', 'source', 'tags',
        ]));
    }

    /** @param array<int, array<string, mixed>>|null $options */
    private function syncOptions(Question $question, ?array $options): void
    {
        if ($options === null) {
            return;
        }

        $question->options()->delete();

        foreach (array_values($options) as $index => $option) {
            $question->options()->create([
                'body' => $option['body'],
                'is_correct' => (bool) $option['is_correct'],
                'order' => $option['order'] ?? $index,
            ]);
        }
    }

    /**
     * Ties this question to the same question in the other medium, so a student who
     * answers one is never served its twin.
     *
     * @param  array<string, mixed>  $data
     */
    private function linkTranslation(Question $question, array $data): void
    {
        $twinId = $data['translation_of_id'] ?? null;

        if ($twinId === null) {
            return;
        }

        $twin = Question::query()->find($twinId);

        if ($twin !== null && $twin->isNot($question)) {
            $question->linkTranslation($twin);
        }
    }

    /** A fresh group id, for callers linking questions outside a request. */
    public static function newTranslationGroup(): string
    {
        return (string) Str::uuid();
    }
}
