<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When each group of leaderboards was last rebuilt - what the app's "updated 5
 * minutes ago" and the panel's refresh settings read. One row per
 * Enums\LeaderboardRefreshGroup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leaderboard_refreshes', function (Blueprint $table): void {
            $table->string('group', 32)->primary();
            // When the rebuild started: the moment the boards' numbers are as of.
            $table->timestamp('built_at')->nullable();
            // "Refresh now" from the panel; the next scheduler minute picks it up.
            $table->timestamp('requested_at')->nullable();
            $table->unsignedInteger('boards')->default(0);
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leaderboard_refreshes');
    }
};
