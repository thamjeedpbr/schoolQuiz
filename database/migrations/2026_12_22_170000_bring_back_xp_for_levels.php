<?php

declare(strict_types=1);

use App\Models\ExamCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Levels climb on XP again; points go back to deciding the leaderboards alone.
 *
 *  - A level's threshold is a number an administrator types, and nothing else
 *    moves it. The Auto curve (thresholds that grew with the question bank) is
 *    gone: adding questions to an early level pushed every later one out of
 *    reach of the children already standing there.
 *  - XP is rebuilt from the answer history, with the values in force on the day
 *    of this migration, and then raised to the threshold of the level each
 *    child already holds - nobody loses a level, or progress into the next.
 *  - questions.first_live_at records when a question could first be served, so
 *    the app can say which ones are new.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('levels', function (Blueprint $table): void {
            $table->renameColumn('points_required', 'xp_required');
            $table->renameIndex('levels_points_required_index', 'levels_xp_required_index');
            $table->dropColumn(['points_manual', 'points_auto']);
        });

        Schema::table('question_responses', function (Blueprint $table): void {
            $table->unsignedSmallInteger('xp_awarded')->default(0)->after('points_awarded');
        });

        foreach (['students', 'student_category_progress'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedInteger('xp_total')->default(0)->after('points_total');
            });
        }

        Schema::table('questions', function (Blueprint $table): void {
            $table->timestamp('first_live_at')->nullable()->after('verified_by')->index();
        });

        DB::statement("UPDATE questions SET first_live_at = GREATEST(verified_at, COALESCE(approved_at, verified_at))
            WHERE verified_at IS NOT NULL AND status = 'active'");

        // Literals, not config: a migration must mean the same thing whenever it runs.
        DB::statement('UPDATE question_responses SET xp_awarded = CASE
            WHEN is_correct = 1 AND attempt_number <= 1 THEN 10
            WHEN is_correct = 1 AND attempt_number = 2 THEN 6
            WHEN is_correct = 1 AND attempt_number = 3 THEN 4
            WHEN is_correct = 1 THEN 3
            WHEN attempt_number <= 1 THEN 2
            ELSE 1 END');

        // An answer or a student with no category belongs to the default one.
        $default = (int) ExamCategory::defaultId();

        foreach (['students' => 'id', 'student_category_progress' => 'student_id'] as $name => $key) {
            $category = "COALESCE({$name}.exam_category_id, {$default})";

            DB::statement("UPDATE {$name} SET xp_total = (
                SELECT COALESCE(SUM(r.xp_awarded), 0) FROM question_responses r
                WHERE r.student_id = {$name}.{$key} AND COALESCE(r.exam_category_id, {$default}) = {$category})");

            DB::statement("UPDATE {$name} SET xp_total = GREATEST(xp_total, (
                SELECT COALESCE(MAX(l.xp_required), 0) FROM levels l
                WHERE l.level_number = {$name}.level AND COALESCE(l.exam_category_id, {$default}) = {$category}))");

            DB::statement("UPDATE {$name} SET level = GREATEST(level, (
                SELECT COALESCE(MAX(l.level_number), 1) FROM levels l
                WHERE l.xp_required <= {$name}.xp_total AND COALESCE(l.exam_category_id, {$default}) = {$category}))");
        }
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropIndex(['first_live_at']);
            $table->dropColumn('first_live_at');
        });

        foreach (['students', 'student_category_progress'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('xp_total'));
        }

        Schema::table('question_responses', fn (Blueprint $table) => $table->dropColumn('xp_awarded'));

        Schema::table('levels', function (Blueprint $table): void {
            $table->renameColumn('xp_required', 'points_required');
            $table->renameIndex('levels_xp_required_index', 'levels_points_required_index');
            $table->unsignedInteger('points_manual')->default(0);
            $table->boolean('points_auto')->default(false);
        });

        DB::table('levels')->update(['points_manual' => DB::raw('points_required')]);
    }
};
