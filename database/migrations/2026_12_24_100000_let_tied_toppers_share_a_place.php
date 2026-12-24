<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One award per student per board, instead of one per place: RANK() gives tied
 * students the same place, and a key on the place kept only one of them.
 */
return new class extends Migration
{
    private const BOARD = ['scope', 'scope_id', 'exam_category_id', 'subject_id', 'grade_id', 'period', 'period_key'];

    public function up(): void
    {
        // Added before the old key goes, so a failure leaves the table guarded.
        Schema::table('topper_awards', function (Blueprint $table): void {
            $table->unique([...self::BOARD, 'student_id'], 'topper_student_unique');
        });

        Schema::table('topper_awards', function (Blueprint $table): void {
            $table->dropUnique('topper_unique');
        });
    }

    /** Refused by the database once two tied students are on record. */
    public function down(): void
    {
        Schema::table('topper_awards', function (Blueprint $table): void {
            $table->unique([...self::BOARD, 'rank'], 'topper_unique');
        });

        Schema::table('topper_awards', function (Blueprint $table): void {
            $table->dropUnique('topper_student_unique');
        });
    }
};
