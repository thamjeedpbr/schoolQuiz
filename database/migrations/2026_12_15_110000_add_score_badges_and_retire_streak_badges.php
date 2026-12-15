<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The reward badges that open after level 15, and the end of the streak badges.
 *
 * A migration rather than only the seeder, because an installed site never runs
 * the seeder again. A code that already exists is left alone - an administrator
 * may have edited it. The level curve is NOT touched: that is live data which
 * decides what children are served, so a site with fewer than 15 levels has to
 * add them in the panel before these badges can be reached.
 *
 * The two streak badges are switched off, not deleted. Children who earned one
 * keep it on their shelf (see ProgressController::badges).
 */
return new class extends Migration
{
    private const STREAK = ['WEEK_STREAK', 'HOT_STREAK'];

    /** code => [icon, ml, en, total points] */
    private const BADGES = [
        'SUPER_HERO' => ['🦸', 'സൂപ്പർ ഹീറോ', 'Super Hero', 20000],
        'RACING_CAR' => ['🏎️', 'റേസിംഗ് കാർ', 'Racing Car', 23000],
        'POLICE_CAR' => ['🚓', 'പോലീസ് കാർ', 'Police Car', 26000],
        'FIRE_ENGINE' => ['🚒', 'ഫയർ എഞ്ചിൻ', 'Fire Engine', 30000],
        'MONSTER_TRUCK' => ['🛻', 'മോൺസ്റ്റർ ട്രക്ക്', 'Monster Truck', 35000],
        'HELICOPTER' => ['🚁', 'ഹെലികോപ്റ്റർ', 'Helicopter', 40000],
        'SPACE_ROCKET' => ['🚀', 'സ്പേസ് റോക്കറ്റ്', 'Space Rocket', 50000],
        'QUIZ_LEGEND' => ['👑', 'ക്വിസ് ലെജൻഡ്', 'Quiz Legend', 60000],
    ];

    public function up(): void
    {
        DB::table('badges')->whereIn('code', self::STREAK)->update(['is_active' => false]);

        $order = (int) DB::table('badges')->max('order');

        foreach (self::BADGES as $code => [$icon, $ml, $en, $points]) {
            DB::table('badges')->insertOrIgnore([
                'code' => $code,
                'icon' => $icon,
                'name' => json_encode(['ml' => $ml, 'en' => $en], JSON_UNESCAPED_UNICODE),
                'description' => json_encode([
                    'ml' => 'ലെവൽ 15 പൂർത്തിയാക്കി '.number_format($points).' പോയിന്റ് നേടുക',
                    'en' => 'Finish level 15 and score '.number_format($points).' points',
                ], JSON_UNESCAPED_UNICODE),
                'criteria' => json_encode(['type' => 'total_points', 'value' => $points, 'after_level' => 15]),
                'order' => ++$order,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('badges')->whereIn('code', array_keys(self::BADGES))->delete();
        DB::table('badges')->whereIn('code', self::STREAK)->update(['is_active' => true]);
    }
};
