<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ExamCategory;

/**
 * The default exam category's id, looked up once per request or job.
 *
 * The feed reads it several times while serving one question (every pool query
 * narrows by category), so it is remembered - but only for as long as a scoped
 * binding lives (AppServiceProvider). A process-wide memo (`once()`) kept a stale
 * id for the life of a queue worker after an admin reordered the categories.
 * Saving or deleting a category forgets it straight away.
 */
final class DefaultExamCategory
{
    private bool $resolved = false;

    private ?int $id = null;

    public function id(): ?int
    {
        if (! $this->resolved) {
            $id = ExamCategory::query()->active()->ordered()->value('id');
            $this->id = $id === null ? null : (int) $id;
            $this->resolved = true;
        }

        return $this->id;
    }

    public function forget(): void
    {
        $this->resolved = false;
        $this->id = null;
    }
}
