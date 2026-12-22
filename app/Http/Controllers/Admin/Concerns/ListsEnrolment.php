<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Concerns;

use App\Services\Reports\Enrolment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Registered / joined / paid / trial / active counts on a place listing -
 * schools and every level of geography above them. Each row carries its own
 * figures, the table sorts and filters on them, and the headline tiles sum
 * them over whatever the filters left.
 *
 * Sorting uses `order`, not `sort`: `sort` belongs to the model's declared
 * list query, which would reject a column it has not heard of.
 */
trait ListsEnrolment
{
    /** The `students` column this listing groups on, e.g. "district_id". */
    abstract protected function enrolmentColumn(): string;

    /**
     * Attach the figures, then narrow and order on them.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function withEnrolment(Builder $query, Request $request): Builder
    {
        $query = Enrolment::fromInput($request->query())->attach($query, $this->enrolmentColumn());

        match ($request->query('students')) {
            'with' => $query->whereRaw('coalesce(enrol.registered, 0) > 0'),
            'without' => $query->whereRaw('coalesce(enrol.registered, 0) = 0'),
            'paid' => $query->whereRaw('coalesce(enrol.paid, 0) > 0'),
            default => null,
        };

        $order = (string) $request->query('order', '');
        if (array_key_exists($order, Enrolment::FIGURES)) {
            // Ahead of the name order the listing already carries, not behind it.
            $query->reorder()->orderByDesc($order)->orderBy($query->getModel()->qualifyColumn('name_en'));
        }

        return $query;
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @return array<string, mixed>
     */
    protected function listData(Builder $query, Request $request): array
    {
        $enrolment = Enrolment::fromInput($request->query());

        return [
            'enrolment' => $enrolment,
            'totals' => Enrolment::totals($query),
            'activeDayChoices' => collect(Enrolment::activeDayChoices())
                ->mapWithKeys(fn (int $d): array => [$d => $d === 1 ? 'Today (24 hours)' : "Last {$d} days"])
                ->all(),
            'orderChoices' => collect(Enrolment::FIGURES)
                ->map(fn (string $label): string => "Most {$label}")
                ->all(),
            'studentChoices' => [
                'with' => 'With students',
                'without' => 'No students yet',
                'paid' => 'With paid students',
            ],
        ];
    }
}
