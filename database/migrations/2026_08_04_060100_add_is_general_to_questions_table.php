<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a question stands on its own in the general feed.
 *
 * True by default, and true for every question written before groups existed:
 * an ordinary bank question is answerable cold, and nothing about adding groups
 * changes that.
 *
 * False marks a question that only makes sense inside its group - "what did the
 * passage say the boy was carrying?" is unanswerable served on its own between
 * two unrelated maths questions. Those are excluded from the feed entirely,
 * including from revision once the bank is exhausted.
 *
 * Not derived from group membership: a question can sit in a group AND still be
 * perfectly good on its own, which is the common case for a plain quiz group.
 * That is a decision the person writing it makes, so it is a column.
 *
 * No index. Nearly every row is true, so filtering on it is not selective enough
 * to be worth one - the existing `questions_feed_index` still does the work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->boolean('is_general')->default(true)->after('is_premium');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropColumn('is_general');
        });
    }
};
