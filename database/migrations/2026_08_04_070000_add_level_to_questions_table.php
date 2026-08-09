<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pins a question to one XP level.
 *
 * Null - the default, and every question written before today - means "any
 * level", exactly as a null `grade_id` means "any class". A question with a level
 * set is served ONLY to students currently at that level.
 *
 * That is deliberately an EXACT match, not "this level and above", and it is the
 * one thing to understand before tagging content with it. A student's level is
 * derived from their XP and climbs on its own, so a question tagged to level 3
 * stops being servable to a child the moment they reach level 4 - including the
 * ones they never saw. Content pinned to a level is content with a window.
 *
 * `nullOnDelete` rather than cascade: deleting a level from the curve must not
 * delete the questions tagged to it. They fall back to "any level", which is the
 * safe direction - visible to everyone rather than to nobody.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->foreignId('level_id')->nullable()->after('exam_category_id')
                ->constrained('levels')->nullOnDelete();

            // The feed asks "level_id is null OR level_id = ?" on every serve.
            $table->index(['status', 'medium', 'level_id']);
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropIndex(['status', 'medium', 'level_id']);
            $table->dropConstrainedForeignId('level_id');
        });
    }
};
