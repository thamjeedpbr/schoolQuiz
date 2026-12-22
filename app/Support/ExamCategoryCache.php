<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ExamCategory;

/**
 * What the app reads about exam categories on every request - which one is the
 * default, and which use classes - loaded in one query and kept for the request.
 *
 * The feed asks on every pool query, so it is remembered - but only for as long
 * as a scoped binding lives (AppServiceProvider). A process-wide memo (`once()`)
 * kept a stale answer for the life of a queue worker after an admin reordered the
 * categories. Saving or deleting a category forgets it straight away.
 */
final class ExamCategoryCache
{
    /** @var array<int, array{active: bool, uses_grades: bool}>|null id => flags, default first */
    private ?array $categories = null;

    private ?int $defaultId = null;

    /** The lowest-`order` active category. */
    public function defaultId(): ?int
    {
        $this->load();

        return $this->defaultId;
    }

    /**
     * Whether a category asks for a class and limits what is served by it.
     * Null means the default category; an unknown id reads as yes, the
     * behaviour every category had before the setting existed.
     */
    public function usesGrades(?int $categoryId): bool
    {
        $this->load();
        $categoryId ??= $this->defaultId;

        return $categoryId === null || ($this->categories[$categoryId]['uses_grades'] ?? true);
    }

    public function forget(): void
    {
        $this->categories = null;
        $this->defaultId = null;
    }

    private function load(): void
    {
        if ($this->categories !== null) {
            return;
        }

        $this->categories = [];

        foreach (ExamCategory::query()->ordered()->get(['id', 'order', 'is_active', 'uses_grades']) as $category) {
            $this->categories[(int) $category->id] = [
                'active' => (bool) $category->is_active,
                'uses_grades' => (bool) $category->uses_grades,
            ];

            if ($this->defaultId === null && $category->is_active) {
                $this->defaultId = (int) $category->id;
            }
        }
    }
}
