<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * What a student does before answering a group's questions.
 *
 * The type decides which content field the group carries and what the app draws
 * above the questions - a passage, a video, or nothing at all.
 */
enum QuestionGroupType: string
{
    use HasEnumHelpers;

    /** Straight to the questions. No reference material. */
    case Quiz = 'quiz';

    /** A passage in `reference_text`, read first. */
    case ReadAndAnswer = 'read_and_answer';

    /** A video at `video_url`, watched first. */
    case WatchAndAnswer = 'watch_and_answer';

    /** Whether this type expects a passage in `reference_text`. */
    public function needsReferenceText(): bool
    {
        return $this === self::ReadAndAnswer;
    }

    /** Whether this type expects a `video_url`. */
    public function needsVideo(): bool
    {
        return $this === self::WatchAndAnswer;
    }

    /**
     * Whether this type carries photos, shown as a carousel above the passage.
     *
     * Read and answer only: a plain themed set goes straight to its questions,
     * and a video set already has its picture.
     */
    public function allowsPhotos(): bool
    {
        return $this === self::ReadAndAnswer;
    }

    /**
     * Whether this type is played five questions at a time, with a report, a
     * certificate and its own leaderboard - the apps' "Special day". A passage or
     * a video is not cut up: its questions belong together.
     */
    public function hasSets(): bool
    {
        return $this === self::Quiz;
    }

    /** The plan feature that opens a group of this type. */
    public function feature(): Feature
    {
        return match ($this) {
            self::Quiz => Feature::GroupQuiz,
            self::ReadAndAnswer => Feature::ReadAndAnswer,
            self::WatchAndAnswer => Feature::WatchAndAnswer,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Quiz => 'Quiz',
            self::ReadAndAnswer => 'Read and answer',
            self::WatchAndAnswer => 'Watch and answer',
        };
    }
}
