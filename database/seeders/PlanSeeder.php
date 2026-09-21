<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BillingPeriod;
use App\Enums\Feature;
use App\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * The plans a fresh install starts with.
 *
 * Prices are ILLUSTRATIVE and in paise - 19900 is ₹199. They are rows precisely
 * so they can be changed by an administrator rather than by a deploy; nothing in
 * the code reads these numbers.
 */
final class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $every = array_map(fn (Feature $f): string => $f->value, Feature::storable());

        // What an account gets with no paid plan: the daily habit and the
        // things that bring a child back to it. No prices - it is not sold.
        Plan::query()->updateOrCreate(['code' => config('quiz.subscription.free_plan_code')], [
            'name' => ['ml' => 'സൗജന്യം', 'en' => 'Free'],
            'description' => [
                'ml' => 'ഡെയ്‌ലി ക്വിസ് എല്ലാ ദിവസവും സൗജന്യം.',
                'en' => 'The Daily Quiz, free every day.',
            ],
            'included_students' => (int) config('quiz.subscription.included_students'),
            'trial_days' => 0,
            'includes_premium' => false,
            'features' => array_map(fn (Feature $f): string => $f->value, Feature::freeDefaults()),
            'is_default' => false,
            'order' => 0,
            'is_active' => true,
        ]);

        $trial = Plan::query()->updateOrCreate(['code' => 'TRIAL'], [
            'name' => ['ml' => 'സൗജന്യ ട്രയൽ', 'en' => 'Free trial'],
            'description' => [
                'ml' => '7 ദിവസം സൗജന്യമായി പരീക്ഷിക്കൂ. കാർഡ് വേണ്ട.',
                'en' => 'Seven days free. No card needed.',
            ],
            'included_students' => (int) config('quiz.subscription.included_students'),
            'trial_days' => (int) config('quiz.subscription.trial_days'),
            'includes_premium' => true,
            // The trial is the whole product, so a family knows what it is buying.
            'features' => $every,
            // Every new account lands here.
            'is_default' => true,
            'order' => 1,
            'is_active' => true,
        ]);

        // The trial has no prices: it buys nothing.
        $trial->prices()->delete();

        $family = Plan::query()->updateOrCreate(['code' => 'FAMILY'], [
            'name' => ['ml' => 'ഫാമിലി പ്ലാൻ', 'en' => 'Family plan'],
            'description' => [
                'ml' => 'രണ്ട് കുട്ടികൾ വരെ. കൂടുതൽ കുട്ടികളെ ചേർക്കാം.',
                'en' => 'Up to two children. Add more whenever you need to.',
            ],
            'included_students' => (int) config('quiz.subscription.included_students'),
            'trial_days' => 0,
            'includes_premium' => true,
            'features' => $every,
            'is_default' => false,
            'order' => 2,
            'is_active' => true,
        ]);

        // A longer cycle is a cheaper cycle, and that discount is a decision -
        // which is why each is its own row rather than the monthly one times N.
        // [cycle, charged, was, extra child, extra child was]. The "was" figure is
        // optional and null on the monthly cycle, so both states are visible in a
        // fresh install rather than only the discounted one.
        $prices = [
            [BillingPeriod::Monthly, 19900, null, 9900, null],
            [BillingPeriod::HalfYearly, 99900, 119400, 49900, 59400],
            [BillingPeriod::Yearly, 169900, 238800, 84900, 118800],
        ];

        foreach ($prices as [$period, $amount, $base, $extra, $baseExtra]) {
            $family->prices()->updateOrCreate(['period' => $period], [
                'amount' => $amount,
                'base_amount' => $base,
                'extra_student_amount' => $extra,
                'base_extra_student_amount' => $baseExtra,
                'currency' => config('quiz.subscription.currency'),
                'is_active' => true,
            ]);
        }
    }
}
