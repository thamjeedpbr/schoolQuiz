<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\Difficulty;
use App\Enums\QuestionType;
use App\Services\Mcp\ToolError;

/** The JSON Schema of one question, shared by create_questions and update_question. */
final class QuestionFields
{
    /** What an assistant tends to call a picture. */
    private const PICTURE_KEYS = ['image', 'image_url', 'photo', 'photo_url', 'picture', 'picture_url'];

    /** @return array<string, mixed> */
    public static function properties(): array
    {
        return [
            'body' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'The question text, in ONE medium (Malayalam or English). For fill_blank, mark each blank as ____ .'],
            'medium' => ['type' => ['string', 'null'], 'enum' => ['ml', 'en', null], 'description' => '"ml" Malayalam, "en" English, null = any medium (only for content with no language in it, e.g. "7 × 8 = ?" with numeric options).'],
            'type' => ['type' => 'string', 'enum' => array_column(QuestionType::cases(), 'value'), 'description' => 'mcq, true_false and image_identify need `options`; match and fill_blank need `payload`.'],
            'difficulty' => ['type' => 'string', 'enum' => array_column(Difficulty::cases(), 'value')],
            'subject_id' => ['type' => 'integer', 'description' => 'From list_lookups.'],
            'grade_id' => ['type' => ['integer', 'null'], 'description' => 'Class id from list_lookups (not the class number). null = any class. A class-N student is served questions of classes 1..N.'],
            'topic_id' => ['type' => ['integer', 'null']],
            'exam_category_id' => ['type' => ['integer', 'null'], 'description' => 'LSS / USS / … from list_lookups: the track this question is in, and only that track\'s students see it. Its subject, topic, level and group must be this category\'s (each carries exam_category_id in list_lookups). null = the first category (LSS).'],
            'level_id' => ['type' => ['integer', 'null'], 'description' => 'Pins the question to exactly one level. Usually leave null.'],
            'options' => [
                'type' => 'array',
                'minItems' => 2,
                'maxItems' => 6,
                'description' => '2-6 choices, at least one is_correct. true_false: exactly two, exactly one correct. Text only - an option cannot hold a picture. Sent on update, it REPLACES all options.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'body' => ['type' => 'string', 'maxLength' => 500],
                        'is_correct' => ['type' => 'boolean'],
                    ],
                    'required' => ['body', 'is_correct'],
                ],
            ],
            'payload' => [
                'type' => 'object',
                'description' => 'match: {"pairs":[{"left":"…","right":"…"}]}. fill_blank: {"blanks":[{"position":1,"accepted":["answer","alternative"],"case_sensitive":false}]}. Optional "hint".',
            ],
            'explanation' => ['type' => ['string', 'null'], 'maxLength' => 2000, 'description' => 'Why the answer is right; shown to the student after answering.'],
            'show_explanation' => ['type' => 'boolean'],
            'points' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 1000, 'description' => 'Leave null to score by difficulty.'],
            'is_premium' => ['type' => 'boolean'],
            'is_general' => ['type' => 'boolean', 'description' => 'Default true. false = only served inside its question group (e.g. a comprehension passage question).'],
            'question_group_id' => ['type' => ['integer', 'null'], 'description' => 'Put the question in this group (same medium as the question).'],
            'translation_of_id' => ['type' => ['integer', 'null'], 'description' => 'Id of the same question in the other medium, to link them as translations.'],
            'year' => ['type' => ['integer', 'null'], 'description' => 'Exam year, for past-paper questions.'],
            'source' => ['type' => ['string', 'null'], 'maxLength' => 150, 'description' => 'Where it came from, e.g. "LSS 2024".'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 50]],
        ];
    }

    /**
     * A NEW question's fields: the same, plus its picture. A link only - ChatGPT
     * passes attachments in top-level arguments, never inside a list.
     *
     * @return array<string, mixed>
     */
    public static function forNew(): array
    {
        return [
            ...self::properties(),
            'image_url' => ['type' => 'string', 'description' => 'https link to the question\'s picture (JPEG, PNG or WebP, up to 4 MB). For one the user attached or has on their device, create the question first, then use set_question_image or get_upload_link.'],
        ];
    }

    /**
     * Tool arguments as the panel form posts them: medium "any" becomes null
     * (the form's "Any medium").
     *
     * A picture is refused rather than dropped: ignoring one would report a
     * success in which it silently never arrived.
     *
     * @param  array<string, mixed>  $question
     * @return array<string, mixed>
     *
     * @throws ToolError
     */
    public static function toFormInput(array $question): array
    {
        if (array_intersect(self::PICTURE_KEYS, array_keys($question)) !== []) {
            throw new ToolError('Send a new question\'s picture as `image_url`, an https link, on the question itself (not in `defaults`). For a picture attached in the chat or on the user\'s device, create the question first, then use set_question_image or get_upload_link.');
        }

        foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
            if (is_array($option) && array_intersect(self::PICTURE_KEYS, array_keys($option)) !== []) {
                throw new ToolError('Options are text only: an option cannot hold a picture. A question has one picture of its own, so put the choices in it (labelled A, B, C, D) and use the labels as the options.');
            }
        }

        if (($question['medium'] ?? null) === 'any') {
            $question['medium'] = null;
        }

        // Status goes through set_question_status, where publishing is checked.
        unset($question['status']);

        return $question;
    }
}
