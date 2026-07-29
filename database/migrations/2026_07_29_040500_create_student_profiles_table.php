<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cached counters for a student. Every value here can be rebuilt from
 * question_responses and xp_transactions - this table exists so the profile screen
 * is one row read rather than an aggregate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            $table->unsignedInteger('points_total')->default(0);     // ranking currency
            $table->unsignedInteger('xp_total')->default(0);         // progression currency
            $table->unsignedSmallInteger('level')->default(1);
            $table->unsignedInteger('stars')->default(0);
            $table->unsignedInteger('coins')->default(0);

            $table->unsignedSmallInteger('streak_current')->default(0);
            $table->unsignedSmallInteger('streak_best')->default(0);
            $table->date('last_activity_date')->nullable();

            $table->unsignedInteger('total_answered')->default(0);
            $table->unsignedInteger('total_correct')->default(0);
            $table->unsignedInteger('total_wrong')->default(0);
            $table->decimal('accuracy', 5, 2)->default(0);
            $table->unsignedBigInteger('total_time_ms')->default(0);

            $table->timestamp('last_daily_reward_at')->nullable();
            $table->timestamps();
        });

        Schema::create('device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 255)->unique();
            $table->enum('platform', ['android', 'ios', 'web']);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
        Schema::dropIfExists('student_profiles');
    }
};
