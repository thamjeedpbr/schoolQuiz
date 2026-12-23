<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\QuestionGroup;
use Illuminate\Database\Eloquent\Builder;

/** The panel's "which question group?" dropdown, for notifications and banners. */
final class QuestionGroupOptions
{
    /**
     * The sets a tap can open: this category's, running or still to come. One
     * already chosen stays in the list whatever became of it.
     *
     * @return array<int, string>
     */
    public static function list(?int $chosenId = null): array
    {
        return QuestionGroup::query()
            ->with('grade')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q
                    ->inExamCategory(AdminCategory::id())
                    ->where('is_active', true)
                    ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now())))
                ->when($chosenId !== null, fn (Builder $q) => $q->orWhere('id', $chosenId)))
            ->latest('id')
            ->limit(200)
            ->get()
            ->mapWithKeys(fn (QuestionGroup $g): array => [$g->id => implode(' · ', array_filter([
                $g->name,
                $g->medium->label(),
                $g->grade !== null ? "Class {$g->grade->number} and up" : 'Any class',
                $g->starts_at?->isFuture() ? 'from '.$g->starts_at->format('j M') : null,
            ]))])
            ->all();
    }
}
