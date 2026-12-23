<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Difficulty;
use App\Enums\QuestionType;
use App\Models\ExamCategory;

/**
 * What one exam category's daily quiz may be built from, as an administrator
 * set it under Content -> Daily quiz (`exam_categories.daily_quiz_rules`).
 *
 * Published, verified, the category's own and the child's medium are not here:
 * they are not choices.
 *
 * Subjects are kept as the ones left OUT, so a subject added later is in.
 */
final readonly class DailyQuizRules
{
    public const CLASSES_OWN_THEN_LOWER = 'own_then_lower';

    public const CLASSES_OWN_ONLY = 'own_only';

    public const CLASSES_ANY = 'any';

    public const CLASS_CHOICES = [
        self::CLASSES_OWN_THEN_LOWER => 'Own class first, then lower classes',
        self::CLASSES_OWN_ONLY => 'Own class only',
        self::CLASSES_ANY => 'Own class, then lower, then higher classes',
    ];

    public const MAX_SIZE = 20;

    /**
     * @param  list<int>  $excludedSubjectIds
     * @param  list<string>  $difficulties
     * @param  list<string>  $types  never ImageIdentify: `photo` decides that
     */
    public function __construct(
        public int $size,
        public array $excludedSubjectIds,
        public array $difficulties,
        public array $types,
        public string $classes,
        public bool $premium,
        public bool $levelPinned,
        public bool $groupOnly,
        public bool $photo,
    ) {}

    public static function forCategory(?int $categoryId): self
    {
        $categoryId ??= ExamCategory::defaultId();
        $saved = $categoryId === null ? null : ExamCategory::query()->find($categoryId)?->daily_quiz_rules;

        return self::fromArray($saved ?? []);
    }

    /** @param  array<string, mixed>  $saved */
    public static function fromArray(array $saved): self
    {
        return new self(
            size: (int) ($saved['size'] ?? config('quiz.daily_quiz.size')),
            excludedSubjectIds: array_values(array_map('intval', $saved['excluded_subject_ids'] ?? [])),
            difficulties: array_values($saved['difficulties'] ?? Difficulty::values()),
            types: array_values($saved['types'] ?? self::typeChoices()),
            classes: $saved['classes'] ?? self::CLASSES_OWN_THEN_LOWER,
            premium: (bool) ($saved['premium'] ?? false),
            levelPinned: (bool) ($saved['level_pinned'] ?? false),
            groupOnly: (bool) ($saved['group_only'] ?? false),
            photo: (bool) ($saved['photo'] ?? false),
        );
    }

    /** @return list<string> the types ticked one by one; photo questions are one switch */
    public static function typeChoices(): array
    {
        return array_values(array_diff(QuestionType::values(), [QuestionType::ImageIdentify->value]));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'size' => $this->size,
            'excluded_subject_ids' => $this->excludedSubjectIds,
            'difficulties' => $this->difficulties,
            'types' => $this->types,
            'classes' => $this->classes,
            'premium' => $this->premium,
            'level_pinned' => $this->levelPinned,
            'group_only' => $this->groupOnly,
            'photo' => $this->photo,
        ];
    }
}
