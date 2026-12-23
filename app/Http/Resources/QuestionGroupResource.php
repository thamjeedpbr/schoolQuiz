<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\QuestionGroup;
use Illuminate\Http\Request;

/**
 * A group as it appears in the list on the home screen - the tile, not the content.
 *
 * Deliberately carries no `reference_text` and no questions: the listing is drawn
 * before a child has chosen anything, and shipping every passage in the app would
 * make the home screen pay for content nobody has opened.
 *
 * No colour and no layout, in line with the house rule - the app draws the tile
 * in its own palette, and an icon is the only artwork a group can contribute.
 */
final class QuestionGroupResource extends BaseApiResource
{
    /** @param  array<int, array{total: int, attended: int, percent: int}>  $progress  by group id */
    public function __construct(QuestionGroup $resource, private readonly array $progress = [])
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'type' => $this->resource->type->value,
            // The plan feature that opens it. The account's own list is on
            // `auth/me`, so the app can draw the lock without a query per tile.
            'feature' => $this->resource->type->feature()->value,
            'medium' => $this->resource->medium->value,
            'name' => $this->resource->name,
            'description' => $this->resource->description,
            'icon_url' => $this->media(QuestionGroup::ICON),
            // Promoted to the home screen. Sent even on the full list so the
            // quizzes screen can mark the same sets the home screen shows.
            'is_featured' => $this->resource->is_featured,
            'grade_id' => $this->resource->grade_id,
            'subject_id' => $this->resource->subject_id,
            // Name included so the app can group and filter sets subject-wise
            // without a second lookup. Interface label: resolved by Accept-Language.
            'subject' => $this->resource->subject === null ? null : [
                'id' => $this->resource->subject->id,
                'name' => $this->resource->subject->translate('name'),
            ],
            // How many questions it holds, so a tile can say "8 questions" without
            // the app fetching the group to count them.
            'question_count' => $this->resource->questions_count ?? $this->resource->questions()->count(),
            // How far this child is, counting only what they can be asked.
            'progress' => $this->progress[$this->resource->id] ?? ['total' => 0, 'attended' => 0, 'percent' => 0],
        ];
    }
}
