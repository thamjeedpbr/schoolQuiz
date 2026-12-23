<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Badge;
use App\Models\Banner;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Reward;
use App\Models\Subject;
use App\Models\Topic;
use App\Support\BannerLink;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * How classes, subjects, topics, exam categories, banners, levels, badges and
 * rewards read to an assistant.
 */
final class ContentPresenter
{
    /** @return array<string, mixed> */
    public static function present(Model $record): array
    {
        $fields = match (true) {
            $record instanceof Grade => [
                'class' => $record->number,
                ...self::words($record, 'name'),
                'active' => $record->is_active,
            ],
            $record instanceof Subject => [
                'code' => $record->code,
                ...self::category($record->exam_category_id),
                ...self::words($record, 'name'),
                'order' => $record->order,
                'active' => $record->is_active,
                'in_timed_quiz' => $record->in_timed_quiz,
                'has_icon' => $record->iconUrl() !== null,
                'icon_url' => $record->iconUrl(),
            ],
            $record instanceof Topic => [
                'subject_id' => $record->subject_id,
                ...self::category($record->getAttribute('exam_category_id')),
                'grade_id' => $record->grade_id,
                'parent_id' => $record->parent_id,
                ...self::words($record, 'name'),
                'order' => $record->order,
                'active' => $record->is_active,
            ],
            $record instanceof ExamCategory => [
                'code' => $record->code,
                ...self::words($record, 'name'),
                'short_name' => $record->short_name,
                ...self::words($record, 'description'),
                'order' => $record->order,
                'is_active' => $record->is_active,
                'is_published' => $record->is_published,
                'in_timed_quiz' => $record->in_timed_quiz,
                'uses_grades' => $record->uses_grades,
                'grades' => $record->grades->pluck('id')->all(),
            ],
            $record instanceof Banner => [
                ...self::category($record->getAttribute('exam_category_id')),
                ...self::words($record, 'tag'),
                ...self::words($record, 'title'),
                ...self::words($record, 'subtitle'),
                ...self::words($record, 'cta_label'),
                'link_to' => BannerLink::read($record->link_url)[0],
                'question_group_id' => BannerLink::read($record->link_url)[1],
                'link_url' => $record->link_url,
                'layout' => $record->layout->value,
                'tap_animation' => $record->tap_animation?->value,
                'order' => $record->order,
                'is_active' => $record->is_active,
                'starts_at' => QuestionPresenter::date($record->starts_at),
                'ends_at' => QuestionPresenter::date($record->ends_at),
                'live_now' => $record->isLive(),
                'image_url' => $record->imageUrl(),
            ],
            $record instanceof Level => [
                'level_number' => $record->level_number,
                ...self::category($record->exam_category_id),
                'xp_required' => $record->xp_required,
                ...self::words($record, 'title'),
            ],
            $record instanceof Badge => [
                'code' => $record->code,
                ...self::words($record, 'name'),
                ...self::words($record, 'description'),
                'icon' => $record->icon,
                'image_url' => $record->iconUrl(),
                'criteria_type' => $record->criteria['type'],
                'criteria_value' => $record->target(),
                'criteria_subject_code' => $record->criteria['subject_code'] ?? null,
                'criteria_after_level' => $record->afterLevel(),
                'order' => $record->order,
                'is_active' => $record->is_active,
            ],
            $record instanceof Reward => [
                'type' => $record->type->value,
                'day_index' => $record->day_index,
                ...self::words($record, 'name'),
                'coins' => (int) ($record->payload['coins'] ?? 0),
                'image_url' => $record->iconUrl(),
                'is_active' => $record->is_active,
            ],
            default => throw new InvalidArgumentException('No presenter for '.$record::class.'.'),
        };

        return ['id' => $record->getKey(), ...$fields, ...QuestionPresenter::stamps($record)];
    }

    /** @return array<string, string|null> both languages of a translatable column */
    private static function words(Model $record, string $field): array
    {
        $value = $record->getAttribute($field);

        return ["{$field}_en" => $value['en'] ?? null, "{$field}_ml" => $value['ml'] ?? null];
    }

    /** @return array{exam_category_id: int|null} null on a row means the default category */
    private static function category(?int $id): array
    {
        return ['exam_category_id' => $id ?? ExamCategory::defaultId()];
    }
}
