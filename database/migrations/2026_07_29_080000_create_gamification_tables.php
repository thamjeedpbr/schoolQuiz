<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Levels, badges and rewards.
 *
 * Every rule here is a row, not code: an admin adds a level, changes what a badge
 * requires, or reworks the daily reward cycle without a deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('levels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('level_number')->unique();
            $table->unsignedInteger('xp_required');
            $table->json('title');                       // {"ml": ..., "en": ...}
            $table->json('reward')->nullable();
            $table->string('icon', 255)->nullable();
            $table->timestamps();

            $table->index('xp_required');
        });

        Schema::create('badges', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->json('name');
            $table->json('description')->nullable();
            $table->string('icon', 255)->nullable();

            // What it takes to earn it, e.g. {"type":"total_correct","value":100}.
            $table->json('criteria');

            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('badge_student', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('badge_id')->constrained()->cascadeOnDelete();

            // Progress towards it, so the app can show "72 / 100" before it is earned.
            $table->unsignedInteger('progress')->default(0);
            $table->timestamp('earned_at')->nullable();
            $table->timestamps();

            // Makes awarding idempotent.
            $table->unique(['student_id', 'badge_id']);
            $table->index(['student_id', 'earned_at']);
        });

        Schema::create('rewards', function (Blueprint $table): void {
            $table->id();
            $table->enum('type', ['daily_login', 'weekly', 'milestone']);
            // Position in the cycle - day 1 to day 7 of the daily login run.
            $table->unsignedTinyInteger('day_index')->nullable();
            $table->json('name')->nullable();
            // {"xp": 50, "coins": 10, "badge_code": null}
            $table->json('payload');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'day_index']);
        });

        Schema::create('reward_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reward_id')->constrained()->cascadeOnDelete();
            $table->date('claimed_for_date');
            $table->json('payload');                     // what was actually granted
            $table->timestamps();

            // A double-tapped claim button cannot double-award.
            $table->unique(['student_id', 'reward_id', 'claimed_for_date']);
            $table->index(['student_id', 'claimed_for_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reward_claims');
        Schema::dropIfExists('rewards');
        Schema::dropIfExists('badge_student');
        Schema::dropIfExists('badges');
        Schema::dropIfExists('levels');
    }
};
