<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Question;
use App\Models\QuestionGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A group with its content and the questions still to answer.
 *
 * The questions go through FeedQuestionResource unchanged, which is what keeps
 * the "answers never leak" rule true here for free: that class has no
 * `is_correct` and no `explanation` field to leak through. A group is a different
 * way of choosing questions, not a different contract for serving them.
 *
 * @property-read QuestionGroup $resource
 */
final class QuestionGroupDetailResource extends BaseApiResource
{
    /**
     * @param  Collection<int, Question>  $questions
     * @param  array{total: int, answered: int, remaining: int}  $progress
     * @param  array<string, mixed>|null  $sets  from GroupSets, when asked for five at a time
     */
    public function __construct(
        QuestionGroup $resource,
        private readonly Collection $questions,
        private readonly array $progress,
        private readonly ?array $sets = null,
    ) {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $payload = [
            'id' => $this->resource->id,
            'type' => $this->resource->type->value,
            'medium' => $this->resource->medium->value,
            'name' => $this->resource->name,
            'description' => $this->resource->description,
            'icon_url' => $this->media(QuestionGroup::ICON),

            // The thing to do before answering. Only one of these is ever set,
            // and which one is decided by `type`.
            'reference_text' => $this->resource->reference_text,
            'video_url' => $this->resource->video_url,

            // Read-and-answer only; empty otherwise. More than one is drawn as a
            // carousel above the passage, in this order.
            'photos' => $this->resource->photos(),

            'grade_id' => $this->resource->grade_id,
            'subject_id' => $this->resource->subject_id,
            // Name included so the app can group and filter sets subject-wise
            // without a second lookup. Interface label: resolved by Accept-Language.
            'subject' => $this->resource->subject === null ? null : [
                'id' => $this->resource->subject->id,
                'name' => $this->resource->subject->translate('name'),
            ],

            // Answered questions are absent rather than flagged: a question this
            // student has retired is finished with, and handing it back - even
            // marked - invites the app to offer it again.
            'progress' => $this->progress,
            'questions' => FeedQuestionResource::collection($this->questions),
        ];

        if ($this->sets === null) {
            return $payload;
        }

        // Special days only, with `?sets=1`: `questions` is then the current
        // set's, and these say where the child stands.
        return [
            ...$payload,
            'sets' => $this->sets['sets'],
            'current_set' => $this->sets['current_set'],
            'report' => $this->sets['report'],
            'certificate' => $this->sets['certificate'],
        ];
    }
}
