<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\QuestionType;
use App\Models\Student;
use App\Models\UserQuestionState;
use App\Support\CurrentStudent;
use Illuminate\Http\Request;

/**
 * A question as the student sees it BEFORE answering.
 *
 * There is no is_correct field and no explanation field anywhere in this class.
 * That is the safeguard: the answer cannot leak through this resource by mistake,
 * because there is nothing here to leak. Answers arrive only in
 * AnsweredQuestionResource, after the student has committed.
 */
final class FeedQuestionResource extends BaseApiResource
{
    private const STUDENT = 'feed_question.student';

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'type' => $this->resource->type->value,
            'difficulty' => $this->resource->difficulty->value,
            // Null when the question suits either language.
            'medium' => $this->resource->medium?->value,
            'body' => $this->resource->body,
            'image' => $this->resource->imageUrl(),
            'grade_id' => $this->resource->grade_id,
            'subject_id' => $this->resource->subject_id,
            'points' => $this->resource->pointsValue(),

            // Added recently, after this student joined: right first time pays
            // extra XP. The app can put a NEW tag on it.
            'is_new' => $this->isNew($request),

            // True when the bank is exhausted and this is one the student has
            // already retired, handed back as practice. Graded and explained,
            // but it scores nothing - the app should say so rather than promise
            // points it will not get.
            // Read from the raw attributes: strict mode throws on getAttribute()
            // for something the query never selected, and an ordinary question
            // legitimately has no such column.
            'is_revision' => (bool) ($this->resource->getAttributes()['is_revision'] ?? false),

            'options' => $this->resource->type->usesOptions()
                ? $this->resource->options->map(fn ($option): array => [
                    'id' => $option->id,
                    'body' => $option->body,
                ])->values()
                : [],

            // Only the parts of the payload a student needs to answer - never the
            // accepted answers for a fill-in-the-blank.
            'payload' => $this->studentPayload(),
        ];
    }

    private function isNew(Request $request): bool
    {
        // Once per request, not once per question: it is a query.
        if (! $request->attributes->has(self::STUDENT)) {
            $request->attributes->set(self::STUDENT, CurrentStudent::tryFrom($request));
        }

        $student = $request->attributes->get(self::STUDENT);

        // Not on a second go: the extra XP is for right first time, and the tag
        // must not promise it to a child who has already missed that.
        return $student instanceof Student
            && $this->resource->isNewTo($student)
            && ! UserQuestionState::query()
                ->where('student_id', $student->id)
                ->where('question_id', $this->resource->id)
                ->where('attempts', '>', 0)
                ->exists();
    }

    /** @return array<string, mixed>|null */
    private function studentPayload(): ?array
    {
        $payload = $this->resource->payload;

        if (! is_array($payload)) {
            return null;
        }

        return match ($this->resource->type) {
            // Both columns, but the right side shuffled - the student builds the mapping.
            QuestionType::Match => [
                'left' => array_map(static fn (array $p): string => $p['left'], $payload['pairs'] ?? []),
                'right' => $this->shuffledRight($payload['pairs'] ?? []),
            ],
            // Positions only. The accepted answers stay on the server.
            QuestionType::FillBlank => [
                'blanks' => array_map(
                    static fn (array $b): array => ['position' => $b['position'] ?? 0],
                    $payload['blanks'] ?? [],
                ),
            ],
            QuestionType::ImageIdentify => ['hint' => $payload['hint'] ?? null],
            default => null,
        };
    }

    /**
     * @param  array<int, array<string, string>>  $pairs
     * @return list<array{index: int, body: string}>
     */
    private function shuffledRight(array $pairs): array
    {
        $right = [];

        foreach ($pairs as $index => $pair) {
            $right[] = ['index' => (int) $index, 'body' => $pair['right']];
        }

        shuffle($right);

        return $right;
    }
}
