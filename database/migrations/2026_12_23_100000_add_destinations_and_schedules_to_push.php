<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a tapped announcement goes, when it goes out, and whether it repeats.
 *
 * `daily_quiz_reminders` is what makes the automatic reminder safe to run every
 * minute: one row per account per day, so a family can never get two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_broadcasts', function (Blueprint $table): void {
            // Enums\PushDestination, and the id it needs (a question group's).
            // No foreign key: a set may be deleted after its announcement went out.
            $table->string('destination', 40)->default('notifications')->after('body');
            $table->unsignedBigInteger('destination_id')->nullable()->after('destination');

            // Enums\PlanAudience: only children who have paid, are on trial, ...
            $table->string('plan_audience', 20)->nullable()->after('medium');

            // Null: sent straight away.
            $table->timestamp('scheduled_at')->nullable()->after('status');

            // Enums\PushRepeat. Each occurrence is a row of its own; sending one
            // creates the next. `repeat_from` is the first one's time, which a
            // monthly message counts from so that the 31st does not drift.
            $table->string('repeat', 10)->nullable()->after('scheduled_at');
            $table->timestamp('repeat_from')->nullable()->after('repeat');
            $table->date('repeat_until')->nullable()->after('repeat_from');

            // Why it was not sent, for the panel.
            $table->string('note')->nullable()->after('failed');

            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('daily_quiz_reminders', function (Blueprint $table): void {
            $table->id();
            $table->date('date');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The children who had not finished when it went out.
            $table->json('student_ids');
            $table->timestamp('created_at')->nullable();

            $table->unique(['date', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_quiz_reminders');

        Schema::table('push_broadcasts', function (Blueprint $table): void {
            $table->dropIndex(['status', 'scheduled_at']);
            $table->dropColumn([
                'destination', 'destination_id', 'plan_audience',
                'scheduled_at', 'repeat', 'repeat_from', 'repeat_until', 'note',
            ]);
        });
    }
};
