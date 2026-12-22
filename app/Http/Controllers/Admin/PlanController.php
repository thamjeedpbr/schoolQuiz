<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\Feature;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\ExamCategory;
use App\Models\Payment;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What can be sold. Prices are a separate screen, because one plan has three.
 *
 * A plan belongs to an exam category (LSS, USS, ...) or to none, which means it
 * is sold to every category. A category's own plans replace the general ones on
 * that category's plans page (Plan::scopeOfferedTo). Each plan covers ONE
 * student: children carry their own plans.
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
        return ['prices', 'examCategory'];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'examCategories' => ExamCategory::query()->ordered()->get()
                ->mapWithKeys(fn (ExamCategory $c): array => [$c->id => $c->code.' — '.$c->translate('name')])
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('plans', 'code')->ignore($record)],
            // The FREE plan is what every unpaid student gets, in any category.
            'exam_category_id' => [
                'nullable', 'integer', 'exists:exam_categories,id',
                Rule::prohibitedIf(fn () => $request->input('code') === config('quiz.subscription.free_plan_code')),
            ],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'array'],
            'description.ml' => ['nullable', 'string', 'max:255'],
            'description.en' => ['nullable', 'string', 'max:255'],
            // One plan, one student. Kept as a column for subscriptions made
            // before plans moved to students; no longer asked for.
            'included_students' => ['exclude'],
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
     * Exactly one plan per category can be the trial new students land on - and
     * one general one, for categories with no trial of their own.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        $validated['exam_category_id'] = $validated['exam_category_id'] ?? null;
        $validated['included_students'] = 1;

        if (! empty($validated['is_default'])) {
            Plan::query()
                ->where(fn ($q) => $validated['exam_category_id'] === null
                    ? $q->whereNull('exam_category_id')
                    : $q->where('exam_category_id', $validated['exam_category_id']))
                ->update(['is_default' => false]);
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
            $plan->is_default => 'New students start on this plan. Make another plan the default first.',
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
