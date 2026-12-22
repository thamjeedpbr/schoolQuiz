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
 * The panel session only. The MCP server and the student API never read it - an
 * assistant names its category, which using() puts in place of the session's for
 * one save, and a student's comes from their own record.
 */
final class AdminCategory
{
    private const SESSION_KEY = 'admin.exam_category_id';

    /** The category named by using(), in place of the session's. */
    private static ?int $named = null;

    /**
     * Runs the callback as if the panel were working on this category, without
     * reading or changing anybody's session. Null means the default category.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function using(?int $categoryId, callable $callback): mixed
    {
        $before = self::$named;
        self::$named = $categoryId ?? ExamCategory::defaultId();

        try {
            return $callback();
        } finally {
            self::$named = $before;
        }
    }

    public static function id(): ?int
    {
        if (self::$named !== null) {
            return self::$named;
        }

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
