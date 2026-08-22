<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a question be written for BOTH mediums at once.
 *
 * Null now means "any medium", the same way a null `grade_id` means "any class"
 * and a null `level_id` means "any level" - one idiom across the three columns
 * that narrow the feed, rather than three different ways of saying "no limit".
 *
 * The bilingual rule is unchanged for everything that has a language. A question
 * WITH a medium is still written in that one language, its twin is still a
 * separate row, and `translation_group_id` still ties the pair together so a
 * child never meets the same question twice.
 *
 * What this adds is the case that rule never covered: content with no language in
 * it. "7 × 8 = ?" with four numeric options, or an image-identification question
 * whose answer is a picture, reads identically to both children - and until now
 * the only way to serve it to both was to store it twice and remember to keep the
 * copies in step.
 *
 * A null-medium question must never be given a translation twin: it already is
 * both languages, and pairing it would retire a question the student never saw.
 * QuestionController::linkTranslation refuses it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->enum('medium', ['ml', 'en'])->nullable()->change();
        });
    }

    public function down(): void
    {
        // Anything left on "any medium" has to pick a language to go back, and
        // Malayalam is the column's original default.
        DB::table('questions')->whereNull('medium')->update(['medium' => 'ml']);

        Schema::table('questions', function (Blueprint $table): void {
            $table->enum('medium', ['ml', 'en'])->default('ml')->nullable(false)->change();
        });
    }
};
