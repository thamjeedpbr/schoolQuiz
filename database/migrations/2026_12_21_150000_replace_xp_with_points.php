<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * XP is gone: points are the one number a child earns, and levels climb on
 * points.
 *
 *  - The level curve's columns become points_required / points_manual /
 *    points_auto. The thresholds keep their values - a correct answer was worth
 *    10 XP and is worth 5-15 points, so the curve costs about the same.
 *  - students.xp_total, question_responses.xp_awarded and the xp_transactions
 *    ledger are dropped.
 *  - Daily rewards pay coins only, so the `xp` key leaves every reward payload.
 *
 * A student's stored `level` is left alone: levels never go down, so nobody
 * loses one they already reached.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('levels', function (Blueprint $table): void {
            $table->renameColumn('xp_required', 'points_required');
            $table->renameColumn('xp_manual', 'points_manual');
            $table->renameColumn('xp_auto', 'points_auto');
        });

        Schema::table('levels', function (Blueprint $table): void {
            $table->renameIndex('levels_xp_required_index', 'levels_points_required_index');
        });

        Schema::table('students', function (Blueprint $table): void {
            $table->dropColumn('xp_total');
        });

        Schema::table('question_responses', function (Blueprint $table): void {
            $table->dropColumn('xp_awarded');
        });

        Schema::dropIfExists('xp_transactions');

        DB::table('rewards')->whereNotNull('payload')->orderBy('id')->each(function (object $reward): void {
            $payload = json_decode((string) $reward->payload, true);

            if (is_array($payload) && array_key_exists('xp', $payload)) {
                unset($payload['xp']);
                DB::table('rewards')->where('id', $reward->id)->update(['payload' => json_encode($payload)]);
            }
        });
    }

    public function down(): void
    {
        Schema::create('xp_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->integer('amount');
            $table->string('reason', 50);
            $table->nullableMorphs('source');
            $table->timestamp('created_at')->nullable();

            $table->index(['student_id', 'created_at']);
        });

        Schema::table('question_responses', function (Blueprint $table): void {
            $table->unsignedSmallInteger('xp_awarded')->default(0)->after('points_awarded');
        });

        Schema::table('students', function (Blueprint $table): void {
            $table->unsignedInteger('xp_total')->default(0)->after('points_total');
        });

        Schema::table('levels', function (Blueprint $table): void {
            $table->renameIndex('levels_points_required_index', 'levels_xp_required_index');
        });

        Schema::table('levels', function (Blueprint $table): void {
            $table->renameColumn('points_required', 'xp_required');
            $table->renameColumn('points_manual', 'xp_manual');
            $table->renameColumn('points_auto', 'xp_auto');
        });
    }
};
