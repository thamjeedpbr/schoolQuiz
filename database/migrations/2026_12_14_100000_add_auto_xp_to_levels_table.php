<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Level targets that follow the question bank.
 *
 * `xp_required` stays the effective threshold - the one column the student path
 * reads - and is now derived by App\Actions\RecalculateLevelCurve.
 *
 * `xp_manual` is what an administrator typed. A manual level uses it; an auto
 * level falls back to it while the level below has no questions pinned to it.
 *
 * `xp_auto` makes the step up to this level "questions pinned to the level below
 * x config('quiz.levels.auto_xp_per_question')". Off for every existing level, so
 * nothing moves until somebody switches a level over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('levels', function (Blueprint $table): void {
            $table->unsignedInteger('xp_manual')->default(0)->after('xp_required');
            $table->boolean('xp_auto')->default(false)->after('xp_manual');
        });

        DB::table('levels')->update(['xp_manual' => DB::raw('xp_required')]);
    }

    public function down(): void
    {
        // The effective value is the one students are on; keep it.
        Schema::table('levels', function (Blueprint $table): void {
            $table->dropColumn(['xp_manual', 'xp_auto']);
        });
    }
};
