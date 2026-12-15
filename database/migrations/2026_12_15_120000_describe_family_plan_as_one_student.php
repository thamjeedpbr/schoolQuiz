<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The seeded Family plan promised "Up to two children. Add more whenever you
 * need to." An account is now one student, so that line is no longer true.
 *
 * Only the seeded wording is replaced; anything an administrator wrote stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        $plan = DB::table('plans')->where('code', 'FAMILY')->first();
        $description = $plan === null ? null : json_decode((string) $plan->description, true);

        if (($description['en'] ?? null) !== 'Up to two children. Add more whenever you need to.') {
            return;
        }

        DB::table('plans')->where('id', $plan->id)->update([
            'description' => json_encode([
                'ml' => 'എല്ലാ ക്വിസുകളും, ഒരു വിദ്യാർത്ഥിക്ക്.',
                'en' => 'Every quiz, for one student.',
            ], JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function down(): void
    {
        // Wording only; nothing to undo.
    }
};
