<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A category either uses classes or does not (docs/exam-tracks-plan.md, rule 3).
 *
 * LSS, USS and NMMS do: a student picks one of the classes ticked against the
 * category, and is served questions of that class and below. PSC or CAT do not:
 * no class is asked for, no class limits what is served, and there is no class
 * leaderboard.
 *
 * Such a student still gets a daily quiz, which is keyed by class - so the class
 * becomes nullable there, and the unique key reads it through `grade_key`, the
 * class or 0 for "no class" (MySQL unique indexes do not deduplicate NULLs, which
 * would let two "no class" sets be made for one day). DailyQuiz keeps it in step.
 * A plain column, not a generated one: MySQL refuses a stored generated column
 * over a foreign key that cascades on delete, which grade_id does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_categories', function (Blueprint $table): void {
            $table->boolean('uses_grades')->default(true)->after('is_published');
        });

        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->foreignId('grade_id')->nullable()->change();
        });

        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->unsignedBigInteger('grade_key')->default(0)->after('grade_id');
        });

        DB::table('daily_quizzes')->update(['grade_key' => DB::raw('COALESCE(grade_id, 0)')]);

        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->unique(['date', 'exam_category_id', 'grade_key', 'medium'], 'daily_quizzes_day_category_class_medium_unique');
        });

        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->dropUnique(['date', 'exam_category_id', 'grade_id', 'medium']);
        });
    }

    public function down(): void
    {
        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->unique(['date', 'exam_category_id', 'grade_id', 'medium']);
        });

        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->dropUnique('daily_quizzes_day_category_class_medium_unique');
            $table->dropColumn('grade_key');
        });

        // Only safe while no class-less daily quiz exists.
        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->foreignId('grade_id')->nullable(false)->change();
        });

        Schema::table('exam_categories', function (Blueprint $table): void {
            $table->dropColumn('uses_grades');
        });
    }
};
