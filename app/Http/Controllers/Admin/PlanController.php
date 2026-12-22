<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\Feature;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Payment;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What can be sold. Prices are a separate screen, because one plan has three.
 *
 * `included_students` is the number of children a plan covers - the default is
 * two, and a family with more buys extra slots.
 */
final class PlanController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Plan::class;
    }

    protected function routeName(): string
    {
        return 'admin.plans';
    }

    protected function viewPath(): string
    {
        return 'plans';
    }

    protected function label(): string
    {
        return 'Plan';
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['prices'];
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('plans', 'code')->ignore($record)],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'array'],
            'description.ml' => ['nullable', 'string', 'max:255'],
            'description.en' => ['nullable', 'string', 'max:255'],
            'included_students' => ['required', 'integer', 'min:1', 'max:20'],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'includes_premium' => ['boolean'],
            'features' => ['nullable', 'array'],
            'features.*' => ['string', Rule::in(array_map(fn (Feature $f): string => $f->value, Feature::storable()))],
            'is_default' => ['boolean'],
            'order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * Exactly one plan can be the one new accounts land on.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        if (! empty($validated['is_default'])) {
            Plan::query()->update(['is_default' => false]);
        }

        // Every box unticked posts nothing at all, which must save as "no
        // features" rather than leave the old list in place.
        $validated['features'] = array_values(array_unique($validated['features'] ?? []));

        return $validated;
    }

    /**
     * Refused for a plan anything still depends on.
     *
     * Deleting cascades to its prices and leaves its subscribers on "no plan",
     * which reads as "every feature but premium" - and a checkout already paid
     * at one of its prices would then fail to apply after the money was taken.
     * The FREE plan is what every unpaid family gets, and the default is where
     * new accounts land. Untick Active instead: it stops selling, nothing breaks.
     */
    public function destroy(Request $request): RedirectResponse
    {
        /** @var Plan $plan */
        $plan = $this->record($request);

        $reason = match (true) {
            $plan->isFree() => 'The FREE plan is what every unpaid family gets, so it cannot be deleted.',
            $plan->is_default => 'New accounts start on this plan. Make another plan the default first.',
            $plan->subscriptions()->exists() => 'Families are on this plan. Untick Active to stop selling it instead.',
            Payment::query()->whereIn('plan_price_id', $plan->prices()->select('id'))->exists()
                => 'Payments were made for this plan. Untick Active to stop selling it instead.',
            default => null,
        };

        if ($reason !== null) {
            return redirect()->route('admin.plans.index')->withErrors(['plan' => $reason]);
        }

        $plan->delete();

        return redirect()->route('admin.plans.index')->with('status', 'Plan deleted.');
    }
}
