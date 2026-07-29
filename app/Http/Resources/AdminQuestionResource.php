<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * The full question, answer key included. Admin routes only - never reachable by a
 * student. The student-facing pair (FeedQuestionResource / AnsweredQuestionResource)
 * arrives with the feed in M3.
 */
final class AdminQuestionResource extends BaseApiResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'medium' => $this->resource->medium->value,
            'translation_group_id' => $this->resource->translation_group_id,

            'grade' => new GradeResource($this->whenLoaded('grade')),
            'subject' => new SubjectResource($this->whenLoaded('subject')),
            'topic' => new TopicResource($this->whenLoaded('topic')),
            'exam_category' => new ExamCategoryResource($this->whenLoaded('examCategory')),

            'type' => $this->resource->type->value,
            'type_label' => $this->resource->type->label(),
            'difficulty' => $this->resource->difficulty->value,

            'body' => $this->resource->body,
            'payload' => $this->resource->payload,
            'explanation' => $this->resource->explanation,

            'points' => $this->resource->pointsValue(),
            'status' => $this->resource->status->value,
            'is_premium' => $this->resource->is_premium,
            'year' => $this->resource->year,
            'source' => $this->resource->source,
            'tags' => $this->resource->tags,

            'options' => QuestionOptionResource::collection($this->whenLoaded('options')),

            'stats' => [
                'served_count' => $this->resource->served_count,
                'correct_count' => $this->resource->correct_count,
                'wrong_count' => $this->resource->wrong_count,
                'avg_time_ms' => $this->resource->avg_time_ms,
            ],

            'created_at' => $this->date('created_at'),
            'updated_at' => $this->date('updated_at'),
        ];
    }
}
