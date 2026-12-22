<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A day's rollup row is kept per exam category.
 *
 * Points stay in the category they were earned in. Keyed only on student, day
 * and subject, a child who answered LSS questions in the morning and switched to
 * PSC in the afternoon had the whole day - LSS answers included - re-filed under
 * PSC by the next answer, because each write re-stamps the row's category.
 *
 * The new key is added before the old one is dropped: both lead with student_id,
 * which the foreign key needs an index for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_student_stats', function (Blueprint $table): void {
            $table->unique(
                ['student_id', 'stat_date', 'exam_category_id', 'subject_id'],
                'daily_student_stats_student_day_category_subject_unique',
            );
        });

        Schema::table('daily_student_stats', function (Blueprint $table): void {
            $table->dropUnique(['student_id', 'stat_date', 'subject_id']);
        });
    }

    public function down(): void
    {
        // Only safe while no student has two categories' rows on one day.
        Schema::table('daily_student_stats', function (Blueprint $table): void {
            $table->unique(['student_id', 'stat_date', 'subject_id']);
        });

        Schema::table('daily_student_stats', function (Blueprint $table): void {
            $table->dropUnique('daily_student_stats_student_day_category_subject_unique');
        });
    }
};
