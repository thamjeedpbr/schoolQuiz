<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\QuestionGroupType;

/** The JSON Schema of a question group's fields, shared by create and update. */
final class GroupFields
{
    /** The columns an update starts from, so a partial edit keeps the rest. */
    public const COLUMNS = [
        'type', 'medium', 'name', 'description', 'reference_text', 'video_url',
        'grade_id', 'subject_id', 'exam_category_id', 'order', 'is_active', 'is_featured', 'starts_at', 'ends_at',
    ];

    /** @return array<string, mixed> */
    public static function properties(): array
    {
        return [
            'type' => ['type' => 'string', 'enum' => array_column(QuestionGroupType::cases(), 'value'), 'description' => 'quiz = a themed set; read_and_answer = a passage (reference_text) and photos, then questions about it; watch_and_answer = a video (video_url), then questions.'],
            'medium' => ['type' => 'string', 'enum' => ['ml', 'en'], 'description' => 'One medium per group; its questions must be in it (or "any").'],
            'name' => ['type' => 'string', 'maxLength' => 200],
            'description' => ['type' => ['string', 'null'], 'maxLength' => 1000],
            'reference_text' => ['type' => ['string', 'null'], 'maxLength' => 20000, 'description' => 'The passage. Required for read_and_answer.'],
            'video_url' => ['type' => ['string', 'null'], 'description' => 'Required for watch_and_answer.'],
            'grade_id' => ['type' => ['integer', 'null'], 'description' => 'Highest class it suits (students of that class and above see it).'],
            'subject_id' => ['type' => ['integer', 'null']],
            'exam_category_id' => ['type' => ['integer', 'null']],
            'order' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999, 'description' => 'Position on the Quizzes screen. Default 0.'],
            'is_active' => ['type' => 'boolean', 'description' => 'Visible to students (inside starts_at/ends_at). New groups start inactive unless set.'],
            'is_featured' => ['type' => 'boolean', 'description' => 'Also promoted on the home screen.'],
            'starts_at' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD HH:MM, India time.'],
            'ends_at' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD HH:MM, India time. After starts_at.'],
        ];
    }

    /** @return array<string, mixed> The picture arguments (photos for read_and_answer, icon for any). */
    public static function pictureProperties(): array
    {
        return [
            'photos' => ['type' => 'array', 'maxItems' => 10, 'items' => self::chatFileItem(), 'description' => 'ChatGPT: photos the user attached in the chat. Read-and-answer only, at most 10 per group.'],
            'photo_urls' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string'], 'description' => 'https links to photos (JPEG/PNG/WebP, up to 4 MB). Read-and-answer only.'],
            'icon' => self::chatFileItem() + ['description' => 'ChatGPT: an attached icon. PNG or WebP with transparency, up to 1 MB.'],
            'icon_url' => ['type' => 'string', 'description' => 'https link to the icon. PNG or WebP, up to 1 MB.'],
        ];
    }

    /** @return array<string, mixed> */
    private static function chatFileItem(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'download_url' => ['type' => 'string'],
                'file_id' => ['type' => 'string'],
                'mime_type' => ['type' => 'string'],
                'file_name' => ['type' => 'string'],
            ],
            'required' => ['download_url', 'file_id'],
        ];
    }
}
