<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One daily quiz per (date, exam category, class, medium) rather than per
 * (date, class, medium): two categories that share a class must each get their
 * own set, built from their own questions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->unique(['date', 'exam_category_id', 'grade_id', 'medium']);
            $table->dropUnique(['date', 'grade_id', 'medium']);
        });
    }

    public function down(): void
    {
        Schema::table('daily_quizzes', function (Blueprint $table): void {
            $table->unique(['date', 'grade_id', 'medium']);
            $table->dropUnique(['date', 'exam_category_id', 'grade_id', 'medium']);
        });
    }
};
