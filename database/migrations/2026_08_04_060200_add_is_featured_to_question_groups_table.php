<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a set is promoted to the home screen.
 *
 * Separate from `is_active` because they answer different questions. Active is
 * "may a child open this at all"; featured is "is it worth a slot on the home
 * screen". Once there are twenty live sets the home screen cannot carry them
 * all, and which ones matter this week is a choice somebody makes rather than
 * whatever happens to sort first.
 *
 * Unfeatured sets are not hidden - every live one is listed on the quizzes
 * screen. Default false, so adding a set is quiet and promoting it is deliberate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_groups', function (Blueprint $table): void {
            $table->boolean('is_featured')->default(false)->after('is_active');

            // The home-screen query is "featured, live, in display order".
            $table->index(['is_featured', 'is_active', 'order']);
        });
    }

    public function down(): void
    {
        Schema::table('question_groups', function (Blueprint $table): void {
            $table->dropIndex(['is_featured', 'is_active', 'order']);
            $table->dropColumn('is_featured');
        });
    }
};
