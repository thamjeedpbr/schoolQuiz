<?php

declare(strict_types=1);

use App\Enums\Feature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which features each plan includes, and the FREE plan an unpaid account falls
 * back to.
 *
 * A JSON list of feature codes rather than a pivot table: the list of possible
 * features is an enum, never joined against, and read whole every time.
 *
 * Existing plans are given every feature, so nobody who has paid loses anything
 * the day this ships. The FREE row is created here as well as in the seeder,
 * because a production database is migrated, not seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->json('features')->nullable()->after('includes_premium');
        });

        $all = json_encode(array_map(fn (Feature $f): string => $f->value, Feature::storable()));

        DB::table('plans')->update(['features' => $all]);

        $code = (string) config('quiz.subscription.free_plan_code');

        if (DB::table('plans')->where('code', $code)->doesntExist()) {
            DB::table('plans')->insert([
                'code' => $code,
                'name' => json_encode(['ml' => 'സൗജന്യം', 'en' => 'Free'], JSON_UNESCAPED_UNICODE),
                'description' => json_encode([
                    'ml' => 'ഡെയ്‌ലി ക്വിസ് എല്ലാ ദിവസവും സൗജന്യം.',
                    'en' => 'The Daily Quiz, free every day.',
                ], JSON_UNESCAPED_UNICODE),
                'included_students' => (int) config('quiz.subscription.included_students'),
                'trial_days' => 0,
                'includes_premium' => false,
                'features' => json_encode(array_map(fn (Feature $f): string => $f->value, Feature::freeDefaults())),
                'is_default' => false,
                'order' => 0,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('plans')->where('code', (string) config('quiz.subscription.free_plan_code'))->delete();

        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('features');
        });
    }
};
