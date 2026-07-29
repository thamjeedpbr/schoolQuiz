<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ranking is three layers, never a live scan of question_responses:
 *
 *   question_responses  --(upsert on each scored answer)-->  daily_student_stats
 *   daily_student_stats    --(scheduled window-function pass)-->  leaderboard_entries
 *   leaderboard_entries --(when a period closes)----------->  topper_awards
 *
 * Every "not applicable" column uses 0 rather than NULL, because MySQL unique
 * indexes do not deduplicate NULLs - two "all subjects" rows would both be
 * allowed, and the boards would silently double.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_student_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->date('stat_date');
            // 0 means "all subjects" - every day has both per-subject rows and one
            // combined row, so a board can be built without summing on the fly.
            $table->unsignedBigInteger('subject_id')->default(0);

            $table->unsignedInteger('points')->default(0);
            $table->unsignedInteger('answered')->default(0);
            $table->unsignedInteger('correct')->default(0);
            $table->unsignedInteger('wrong')->default(0);
            $table->unsignedBigInteger('time_spent_ms')->default(0);

            // The student's grouping, denormalised so every scope is a single-table
            // GROUP BY with no joins. 0 where the student has no school.
            $table->unsignedBigInteger('student_grade_id')->default(0);
            $table->unsignedBigInteger('exam_category_id')->default(0);
            $table->unsignedBigInteger('school_id')->default(0);
            $table->unsignedBigInteger('sub_district_id')->default(0);
            $table->unsignedBigInteger('district_id')->default(0);
            $table->unsignedBigInteger('state_id')->default(0);

            $table->timestamps();

            $table->unique(['student_id', 'stat_date', 'subject_id']);
            $table->index(['stat_date', 'subject_id', 'school_id']);
            $table->index(['stat_date', 'subject_id', 'district_id']);
            $table->index(['stat_date', 'subject_id', 'student_grade_id']);
            $table->index(['stat_date', 'subject_id', 'exam_category_id']);
        });

        Schema::create('leaderboard_entries', function (Blueprint $table): void {
            $table->id();

            $table->enum('scope', ['overall', 'grade', 'school', 'sub_district', 'district', 'state']);
            $table->unsignedBigInteger('scope_id')->default(0);      // 0 for overall

            // Filters, orthogonal to scope, so "USS Maths toppers in this district"
            // is one row rather than a special query.
            $table->unsignedBigInteger('exam_category_id')->default(0);
            $table->unsignedBigInteger('subject_id')->default(0);
            $table->unsignedBigInteger('grade_id')->default(0);

            $table->enum('period', ['daily', 'weekly', 'monthly', 'yearly', 'all_time']);
            $table->string('period_key', 12);                        // 2026-W31, 2026-07, ALL

            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('points')->default(0);
            $table->unsignedInteger('answered')->default(0);
            $table->unsignedInteger('correct')->default(0);
            $table->decimal('accuracy', 5, 2)->default(0);
            $table->unsignedInteger('rank')->default(0);
            $table->timestamp('computed_at')->nullable();

            $table->unique(
                ['scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id', 'period', 'period_key', 'student_id'],
                'leaderboard_unique',
            );
            $table->index(
                ['scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id', 'period', 'period_key', 'rank'],
                'leaderboard_read',
            );
            $table->index(['student_id', 'period', 'period_key']);
        });

        Schema::create('topper_awards', function (Blueprint $table): void {
            $table->id();

            $table->enum('scope', ['overall', 'grade', 'school', 'sub_district', 'district', 'state']);
            $table->unsignedBigInteger('scope_id')->default(0);
            $table->unsignedBigInteger('exam_category_id')->default(0);
            $table->unsignedBigInteger('subject_id')->default(0);
            $table->unsignedBigInteger('grade_id')->default(0);

            $table->enum('period', ['daily', 'weekly', 'monthly', 'yearly', 'all_time']);
            $table->string('period_key', 12);

            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('rank');
            $table->unsignedInteger('points')->default(0);
            $table->foreignId('badge_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('awarded_at');
            $table->timestamps();

            // One winner per position per board, forever - leaderboards can be
            // rebuilt afterwards without rewriting history.
            $table->unique(
                ['scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id', 'period', 'period_key', 'rank'],
                'topper_unique',
            );
            $table->index(['student_id', 'awarded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topper_awards');
        Schema::dropIfExists('leaderboard_entries');
        Schema::dropIfExists('daily_student_stats');
    }
};
