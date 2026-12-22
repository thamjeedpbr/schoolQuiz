<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\SubscriptionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * How many children a school, sub-district, district or state has brought in,
 * and how far along they are: registered, started playing, paying, on a trial,
 * and recently active.
 *
 * Counted from `students`, grouped on its own denormalised geography columns
 * (school_id, sub_district_id, district_id, state_id) - the same single-table
 * group-by the rankings use, so every screen counts a child in the same place.
 *
 * - **Registered**: every student profile naming the place, deleted ones left out.
 * - **Joined**: registered and has answered at least one question.
 * - **Paid**: the child's own subscription, in the exam category they are in
 *   now, is a plan (not a trial) and still runs.
 * - **Trial**: the child is inside that category's free trial.
 * - **Active**: the child answered, or the family signed in, within the window.
 *
 * Read-only, and nothing here is cached: these are live counts.
 */
final class Enrolment
{
    /** The figures, in the order every screen shows them. */
    public const FIGURES = [
        'registered' => 'Registered',
        'joined' => 'Joined',
        'paid' => 'Paid',
        'trial' => 'On trial',
        'active' => 'Active',
    ];

    /** The geography columns students can be grouped on. */
    public const GROUPS = ['school_id', 'sub_district_id', 'district_id', 'state_id'];

    /**
     * @param  int  $activeDays  "active" means seen within this many days
     * @param  CarbonImmutable|null  $from  count only students registered on or after this day
     * @param  CarbonImmutable|null  $to  ...and on or before this day
     */
    public function __construct(
        public readonly int $activeDays,
        public readonly ?CarbonImmutable $from = null,
        public readonly ?CarbonImmutable $to = null,
    ) {}

    /**
     * Read the window and the registration dates from a listing's query string,
     * falling back to the configured window for anything missing or unexpected.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(array $input): self
    {
        $choices = self::activeDayChoices();
        $days = (int) ($input['active_days'] ?? 0);

        return new self(
            in_array($days, $choices, true) ? $days : (int) config('quiz.enrolment.active_days', 7),
            self::date($input['joined_from'] ?? null)?->startOfDay(),
            self::date($input['joined_to'] ?? null)?->endOfDay(),
        );
    }

    /** @return list<int> */
    public static function activeDayChoices(): array
    {
        return array_values(array_map('intval', (array) config('quiz.enrolment.active_day_choices', [1, 7, 30, 90])));
    }

    /**
     * One row per place: `group_id` plus every figure. Places nobody named are
     * simply absent - left-join it and read a missing row as zero.
     */
    public function perGroup(string $column): Builder
    {
        if (! in_array($column, self::GROUPS, true)) {
            throw new \InvalidArgumentException("Cannot group students by [{$column}].");
        }

        $now = now();
        $since = $now->copy()->subDays($this->activeDays);
        $paying = [SubscriptionStatus::Active->value, SubscriptionStatus::Cancelled->value];

        return DB::table('students as st')
            ->join('users as acct', 'acct.id', '=', 'st.user_id')
            // The child's current subscription: the newest row for the category
            // they are in, as Student::currentSubscription() reads it.
            ->leftJoin('subscriptions as sub', 'sub.id', '=', DB::raw(
                '(select max(s2.id) from subscriptions s2 where s2.student_id = st.id'
                .' and s2.exam_category_id <=> st.exam_category_id)'
            ))
            ->where('st.status', '!=', 'deleted')
            ->whereNotNull("st.{$column}")
            ->when($this->from, fn (Builder $q, CarbonImmutable $from) => $q->where('st.created_at', '>=', $from))
            ->when($this->to, fn (Builder $q, CarbonImmutable $to) => $q->where('st.created_at', '<=', $to))
            ->groupBy("st.{$column}")
            ->select("st.{$column} as group_id")
            ->selectRaw('count(*) as registered')
            ->selectRaw('sum(case when st.total_answered > 0 then 1 else 0 end) as joined')
            ->selectRaw(
                'sum(case when sub.status in (?, ?) and sub.ends_at >= ? then 1 else 0 end) as paid',
                [...$paying, $now],
            )
            ->selectRaw(
                'sum(case when sub.status = ? and sub.ends_at >= ? then 1 else 0 end) as trial',
                [SubscriptionStatus::Trialing->value, $now],
            )
            ->selectRaw(
                'sum(case when st.last_active_at >= ? or acct.last_active_at >= ? then 1 else 0 end) as active',
                [$since, $since],
            );
    }

    /**
     * Put every figure on a listing's rows, as zero where nobody is counted, so
     * the listing can sort and filter on them like ordinary columns.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @return EloquentBuilder<TModel>
     */
    public function attach(EloquentBuilder $query, string $column): EloquentBuilder
    {
        $table = $query->getModel()->getTable();

        $query->leftJoinSub($this->perGroup($column), 'enrol', 'enrol.group_id', '=', "{$table}.id")
            ->select("{$table}.*");

        foreach (array_keys(self::FIGURES) as $figure) {
            $query->selectRaw("coalesce(enrol.{$figure}, 0) as {$figure}");
        }

        return $query;
    }

    /**
     * The figures summed over a listing that went through attach(), filters and
     * all - the headline numbers above the table.
     *
     * @param  EloquentBuilder<covariant \Illuminate\Database\Eloquent\Model>|Builder  $listing
     * @return array<string, int>
     */
    public static function totals(EloquentBuilder|Builder $listing): array
    {
        $base = $listing instanceof EloquentBuilder ? $listing->toBase() : $listing;
        $inner = $base->cloneWithout(['orders', 'limit', 'offset']);

        $query = DB::query()->fromSub($inner, 'listed');
        foreach (array_keys(self::FIGURES) as $figure) {
            $query->selectRaw("coalesce(sum({$figure}), 0) as {$figure}");
        }
        $query->selectRaw('count(*) as places')
            ->selectRaw('coalesce(sum(case when registered > 0 then 1 else 0 end), 0) as places_with_students');

        $row = (array) $query->first();

        return array_map('intval', $row);
    }

    /** A figure as a share of registered, rounded - "40%" - or null when there is nobody to share. */
    public static function percent(int|string|null $figure, int|string|null $registered): ?string
    {
        $registered = (int) $registered;

        return $registered > 0 ? round(((int) $figure / $registered) * 100).'%' : null;
    }

    /**
     * One table cell: the figure, with its share of registered beside it, and a
     * link through to the schools behind it when there is one.
     */
    public static function cell(object $row, string $figure, ?string $url = null): HtmlString
    {
        $value = (int) ($row->{$figure} ?? 0);
        $registered = (int) ($row->registered ?? 0);

        if ($value === 0) {
            return new HtmlString('<span class="text-slate-300 tabular-nums">0</span>');
        }

        $number = e(number_format($value));
        $number = $url === null
            ? $number
            : '<a href="'.e($url).'" class="underline decoration-slate-300 hover:decoration-slate-700">'.$number.'</a>';

        $pct = $figure === 'registered' ? null : self::percent($value, $registered);

        return new HtmlString(
            '<span class="tabular-nums font-medium text-slate-800">'.$number.'</span>'
            .($pct === null ? '' : ' <span class="text-xs text-slate-400">'.e($pct).'</span>')
        );
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}
