<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BillingPeriod;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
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
        $extras = AppSettings::extraStudentsEnabled();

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
            // A base at or below what is charged is not a discount, and showing
            // one would be a lie told in the shop window.
            'base_amount_rupees' => ['nullable', 'numeric', 'min:0', 'max:1000000', 'gt:amount_rupees'],
            // Hidden from the form while extra children are switched off under
            // System -> Settings; whatever is stored is then left as it is.
            'extra_student_rupees' => $extras
                ? ['required', 'numeric', 'min:0', 'max:1000000']
                : ['exclude'],
            'base_extra_student_rupees' => $extras
                ? ['nullable', 'numeric', 'min:0', 'max:1000000', 'gt:extra_student_rupees']
                : ['exclude'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        $paise = static fn (mixed $rupees): ?int => $rupees === null || $rupees === ''
            ? null
            : (int) round(((float) $rupees) * 100);

        $amount = $paise($validated['amount_rupees']);
        $base = $paise($validated['base_amount_rupees'] ?? null);

        // Absent while extra children are switched off: keep what is stored.
        $extra = array_key_exists('extra_student_rupees', $validated)
            ? [
                'extra_student_amount' => $paise($validated['extra_student_rupees']),
                'base_extra_student_amount' => $paise($validated['base_extra_student_rupees'] ?? null),
            ]
            : [];

        unset(
            $validated['amount_rupees'], $validated['base_amount_rupees'],
            $validated['extra_student_rupees'], $validated['base_extra_student_rupees'],
        );

        return [
            ...$validated,
            'amount' => $amount,
            'base_amount' => $base,
            ...$extra,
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
            'extraStudentsEnabled' => AppSettings::extraStudentsEnabled(),
        ];
    }

    /**
     * Refused once anything points at the price.
     *
     * A checkout reserved at this price is applied from it when the gateway
     * reports back; deleted, a family's paid money would apply to nothing. A
     * subscription naming it would lose what it pays. Untick Active instead.
     */
    public function destroy(Request $request): RedirectResponse
    {
        /** @var PlanPrice $price */
        $price = $this->record($request);

        if (Payment::query()->where('plan_price_id', $price->id)->exists()
            || Subscription::query()->where('plan_price_id', $price->id)->exists()) {
            return redirect()->route('admin.plan-prices.index')->withErrors([
                'price' => 'Families have paid or are subscribed at this price. Untick Active to stop selling it instead.',
            ]);
        }

        $price->delete();

        return redirect()->route('admin.plan-prices.index')->with('status', 'Price deleted.');
    }
}
