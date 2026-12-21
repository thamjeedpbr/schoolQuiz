<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Question;
use App\Models\QuestionGroup;

/** How a question group reads to an assistant (the admin view). */
final class GroupPresenter
{
    public const RELATIONS = ['grade', 'subject', 'examCategory', 'creator:id,name', 'media', 'questions.grade', 'questions.subject'];

    /** @return array<string, mixed> */
    public static function full(QuestionGroup $group): array
    {
        return [
            'id' => $group->id,
            'type' => $group->type->value,
            'medium' => $group->medium->value,
            'name' => $group->name,
            'description' => $group->description,
            'reference_text' => $group->reference_text,
            'video_url' => $group->video_url,
            'grade' => QuestionPresenter::ref($group->grade, 'name'),
            'subject' => QuestionPresenter::ref($group->subject, 'name'),
            'exam_category' => QuestionPresenter::ref($group->examCategory, 'name'),
            'order' => $group->order,
            'is_active' => $group->is_active,
            'is_featured' => $group->is_featured,
            'live_now' => $group->isLive(),
            'starts_at' => QuestionPresenter::date($group->starts_at),
            'ends_at' => QuestionPresenter::date($group->ends_at),
            'icon_url' => $group->iconUrl(),
            // Every stored photo with its id (for remove_question_group_photo);
            // `served` says whether students see them - read-and-answer only.
            'photos' => $group->getMedia(QuestionGroup::PHOTOS)->sortBy('order_column')
                ->map(fn ($m): array => ['id' => (int) $m->id, 'url' => $m->getFullUrl()])->values()->all(),
            'photos_served' => $group->type->allowsPhotos(),
            'questions' => $group->questions->map(fn (Question $q): array => [
                ...QuestionPresenter::summary($q),
                'order_in_group' => $q->getRelationValue('pivot')?->getAttribute('order'),
            ])->values()->all(),
            'created_by' => $group->creator?->name,
            ...QuestionPresenter::stamps($group),
            'edit_url' => route('admin.question-groups.edit', $group),
        ];
    }
}
