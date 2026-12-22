<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Points, level and streak are kept per exam category (docs/exam-tracks-plan.md,
 * decision 1): LSS points stay in LSS, PSC points in PSC.
 *
 * The counters on `students` stay the progress of the category the student is on
 * now - every screen, badge and reward reads them, and keeps doing so. This table
 * parks the progress of the categories they are NOT on. Switching category saves
 * the current counters here and loads the new category's (SwitchCategoryProgress),
 * so a row exists only for a category the student has left.
 *
 * Coins are not here: they come from daily rewards rather than answers, and stay
 * with the child.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_category_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_category_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('points_total')->default(0);
            $table->unsignedSmallInteger('level')->default(1);
            $table->unsignedSmallInteger('streak_current')->default(0);
            $table->unsignedSmallInteger('streak_best')->default(0);
            $table->date('last_activity_date')->nullable();
            $table->unsignedInteger('total_answered')->default(0);
            $table->unsignedInteger('total_correct')->default(0);
            $table->unsignedInteger('total_wrong')->default(0);
            $table->decimal('accuracy', 5, 2)->default(0);
            $table->unsignedBigInteger('total_time_ms')->default(0);
            $table->timestamps();

            $table->unique(['student_id', 'exam_category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_category_progress');
    }
};
