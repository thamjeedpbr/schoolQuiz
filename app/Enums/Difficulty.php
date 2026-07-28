<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

enum Difficulty: string
{
    use HasEnumHelpers;

    case Easy = 'easy';
    case Medium = 'medium';
    case Hard = 'hard';

    /**
     * Numeric rank used to order the feed easy -> hard. Kept as a method rather
     * than the backing value so more bands can be inserted later without a
     * data migration.
     */
    public function level(): int
    {
        return match ($this) {
            self::Easy => 1,
            self::Medium => 2,
            self::Hard => 3,
        };
    }

    public function next(): ?self
    {
        return match ($this) {
            self::Easy => self::Medium,
            self::Medium => self::Hard,
            self::Hard => null,
        };
    }

    public function previous(): ?self
    {
        return match ($this) {
            self::Easy => null,
            self::Medium => self::Easy,
            self::Hard => self::Medium,
        };
    }

    /** Base points for a correct answer at this difficulty. */
    public function points(): int
    {
        return (int) config("quiz.scoring.points.{$this->value}");
    }

    /**
     * Bands from easiest upward - the feed's fallback ladder walks this.
     *
     * @return list<self>
     */
    public static function ascending(): array
    {
        return [self::Easy, self::Medium, self::Hard];
    }
}
