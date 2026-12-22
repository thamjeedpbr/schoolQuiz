<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ExamCategory;
use Illuminate\Support\Collection;

/**
 * The exam category the admin panel is working on.
 *
 * Each category is its own track (docs/exam-tracks-plan.md), so the panel shows one
 * at a time: questions, subjects, topics, levels, sets, banners, students and the
 * reports are that category's, and what is created lands in it. Chosen from the
 * sidebar and kept in the session; until then, the default category (LSS).
 *
 * The panel session only. The MCP server and the student API never read this - an
 * assistant names its category, and a student's comes from their own record.
 */
final class AdminCategory
{
    private const SESSION_KEY = 'admin.exam_category_id';

    public static function id(): ?int
    {
        $chosen = session(self::SESSION_KEY);

        // A category switched off or deleted since it was chosen falls back to
        // the default rather than leaving the panel on a track nobody can see.
        if (is_int($chosen) && ExamCategory::query()->active()->whereKey($chosen)->exists()) {
            return $chosen;
        }

        return ExamCategory::defaultId();
    }

    public static function current(): ?ExamCategory
    {
        $id = self::id();

        return $id === null ? null : ExamCategory::query()->find($id);
    }

    public static function set(int $categoryId): void
    {
        session()->put(self::SESSION_KEY, $categoryId);
    }

    /** @return Collection<int, ExamCategory> */
    public static function choices(): Collection
    {
        return ExamCategory::query()->active()->ordered()->get();
    }
}
