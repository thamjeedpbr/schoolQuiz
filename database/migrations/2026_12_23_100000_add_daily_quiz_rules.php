<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each exam category's daily quiz may draw from.
 *
 * Null until an administrator saves the Daily quiz screen, which reads as the
 * defaults in Support\DailyQuizRules - the behaviour before there was a screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_categories', function (Blueprint $table): void {
            $table->json('daily_quiz_rules')->nullable()->after('in_timed_quiz');
        });
    }

    public function down(): void
    {
        Schema::table('exam_categories', fn (Blueprint $table) => $table->dropColumn('daily_quiz_rules'));
    }
};
