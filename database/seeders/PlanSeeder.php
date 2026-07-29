<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BillingPeriod;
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
        $trial = Plan::query()->updateOrCreate(['code' => 'TRIAL'], [
            'name' => ['ml' => 'സൗജന്യ ട്രയൽ', 'en' => 'Free trial'],
            'description' => [
                'ml' => '7 ദിവസം സൗജന്യമായി പരീക്ഷിക്കൂ. കാർഡ് വേണ്ട.',
                'en' => 'Seven days free. No card needed.',
            ],
            'included_students' => (int) config('quiz.subscription.included_students'),
            'trial_days' => (int) config('quiz.subscription.trial_days'),
            'includes_premium' => true,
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
            'is_default' => false,
            'order' => 2,
            'is_active' => true,
        ]);

        // A longer cycle is a cheaper cycle, and that discount is a decision -
        // which is why each is its own row rather than the monthly one times N.
        $prices = [
            [BillingPeriod::Monthly, 19900, 9900],
            [BillingPeriod::HalfYearly, 99900, 49900],
            [BillingPeriod::Yearly, 169900, 84900],
        ];

        foreach ($prices as [$period, $amount, $extra]) {
            $family->prices()->updateOrCreate(['period' => $period], [
                'amount' => $amount,
                'extra_student_amount' => $extra,
                'currency' => config('quiz.subscription.currency'),
                'is_active' => true,
            ]);
        }
    }
}
