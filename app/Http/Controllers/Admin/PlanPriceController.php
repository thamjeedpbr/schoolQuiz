<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BillingPeriod;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Plan;
use App\Models\PlanPrice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A plan at one cadence.
 *
 * Amounts are entered in RUPEES and stored in PAISE. An admin typing 199 must
 * not have to know the database keeps 19900, and nobody should be typing
 * trailing zeroes to make a price work.
 */
final class PlanPriceController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return PlanPrice::class;
    }

    protected function routeName(): string
    {
        return 'admin.plan-prices';
    }

    protected function viewPath(): string
    {
        return 'plan-prices';
    }

    protected function label(): string
    {
        return 'Price';
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['plan'];
    }

    /** @return Builder<PlanPrice> */
    protected function query(Request $request): Builder
    {
        return PlanPrice::query()->orderBy('plan_id')->orderBy('amount');
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'period' => [
                'required',
                Rule::enum(BillingPeriod::class),
                // One price per plan per cadence, or the app cannot know which to show.
                Rule::unique('plan_prices', 'period')
                    ->where('plan_id', $request->integer('plan_id'))
                    ->ignore($record),
            ],
            'amount_rupees' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'extra_student_rupees' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        $amount = (int) round(((float) $validated['amount_rupees']) * 100);
        $extra = (int) round(((float) $validated['extra_student_rupees']) * 100);

        unset($validated['amount_rupees'], $validated['extra_student_rupees']);

        return [
            ...$validated,
            'amount' => $amount,
            'extra_student_amount' => $extra,
            'currency' => config('quiz.subscription.currency'),
        ];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'plans' => Plan::query()->ordered()->get()
                ->mapWithKeys(fn (Plan $p): array => [$p->id => $p->translate('name').' ('.$p->code.')'])->all(),
            'periods' => collect(BillingPeriod::cases())
                ->mapWithKeys(fn (BillingPeriod $p): array => [$p->value => $p->label()])->all(),
        ];
    }
}
