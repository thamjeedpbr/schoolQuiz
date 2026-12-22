<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\RewardType;
use App\Models\Badge;
use App\Models\Level;
use App\Models\Reward;
use Illuminate\Database\Seeder;

/**
 * The starting level curve, badges and daily-reward cycle.
 *
 * All three are data. Re-costing a level, adding a badge or lengthening the reward
 * run is an admin change, not a deploy - and because a student's level is derived
 * from their points rather than incremented, re-costing the curve recalculates
 * everybody correctly.
 */
final class GamificationSeeder extends Seeder
{
    /** level => [points required, Malayalam title, English title] */
    private const LEVELS = [
        1 => [0, 'തുടക്കക്കാരൻ', 'Beginner'],
        2 => [100, 'പഠിതാവ്', 'Learner'],
        3 => [300, 'മിടുക്കൻ', 'Bright'],
        4 => [600, 'വിദഗ്ധൻ', 'Skilled'],
        5 => [1000, 'സമർത്ഥൻ', 'Sharp'],
        6 => [1600, 'പ്രതിഭ', 'Talented'],
        7 => [2400, 'വിജ്ഞാനി', 'Scholar'],
        8 => [3400, 'പണ്ഡിതൻ', 'Expert'],
        9 => [4600, 'ഗുരു', 'Master'],
        10 => [6000, 'ചാമ്പ്യൻ', 'Champion'],
        11 => [7600, 'സൂപ്പർ ചാമ്പ്യൻ', 'Super Champion'],
        12 => [9400, 'നായകൻ', 'Hero'],
        13 => [11400, 'മഹാരഥൻ', 'Titan'],
        14 => [13600, 'ഇതിഹാസം', 'Legend'],
        15 => [16000, 'മഹാഗുരു', 'Grand Master'],
        // Past 15, so that "finished level 15" is something a child can do -
        // it is what opens the score badges below.
        16 => [18600, 'സൂപ്പർ സ്റ്റാർ', 'Superstar'],
    ];

    /**
     * code => [ml, en, description ml, description en, criteria, order]
     *
     * The badges earned by score after level 15 are not here: they are added by
     * the 2026_12_15_110000 migration, so installed sites get them too.
     */
    private const BADGES = [
        'FIRST_STEPS' => [
            'ആദ്യ ചുവട്', 'First Steps',
            'ആദ്യ ചോദ്യത്തിന് ഉത്തരം നൽകുക', 'Answer your first question',
            ['type' => 'total_answered', 'value' => 1], 1,
        ],
        'TEN_CORRECT' => [
            'പത്ത് ശരി', 'Ten Correct',
            '10 ചോദ്യങ്ങൾക്ക് ശരിയായ ഉത്തരം', 'Answer 10 questions correctly',
            ['type' => 'total_correct', 'value' => 10], 2,
        ],
        'CENTURY' => [
            'സെഞ്ചുറി', 'Century',
            '100 ചോദ്യങ്ങൾക്ക് ശരിയായ ഉത്തരം', 'Answer 100 questions correctly',
            ['type' => 'total_correct', 'value' => 100], 3,
        ],
        'MATHS_MASTER' => [
            'ഗണിത വിദഗ്ധൻ', 'Maths Master',
            'ഗണിതത്തിൽ 80% വൈദഗ്ധ്യം നേടുക', 'Reach 80% mastery in Mathematics',
            ['type' => 'subject_mastery', 'value' => 80, 'subject_code' => 'MATHS'], 6,
        ],
        'LEVEL_FIVE' => [
            'അഞ്ചാം നില', 'Level Five',
            'ലെവൽ 5 എത്തുക', 'Reach level 5',
            ['type' => 'level', 'value' => 5], 7,
        ],
    ];

    /**
     * day => coins - a seven-day run that rewards coming back. Coins only:
     * points come from answers alone, so the leaderboards and levels stay a
     * measure of what a child got right.
     */
    private const DAILY_REWARDS = [
        1 => 5,
        2 => 5,
        3 => 10,
        4 => 10,
        5 => 15,
        6 => 20,
        7 => 50,
    ];

    public function run(): void
    {
        foreach (self::LEVELS as $number => [$points, $ml, $en]) {
            // The default category's ladder: each category has its own, and a
            // re-run must not rewrite another category's level of this number.
            Level::query()->inExamCategory(null)->updateOrCreate(
                ['level_number' => $number],
                ['points_required' => $points, 'title' => ['ml' => $ml, 'en' => $en]],
            );
        }

        foreach (self::BADGES as $code => [$nameMl, $nameEn, $descMl, $descEn, $criteria, $order]) {
            Badge::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => ['ml' => $nameMl, 'en' => $nameEn],
                    'description' => ['ml' => $descMl, 'en' => $descEn],
                    'criteria' => $criteria,
                    'order' => $order,
                    'is_active' => true,
                ],
            );
        }

        foreach (self::DAILY_REWARDS as $day => $coins) {
            Reward::query()->updateOrCreate(
                ['type' => RewardType::DailyLogin, 'day_index' => $day],
                [
                    'name' => ['ml' => "ദിവസം {$day}", 'en' => "Day {$day}"],
                    'payload' => ['coins' => $coins, 'badge_code' => null],
                    'is_active' => true,
                ],
            );
        }
    }
}
