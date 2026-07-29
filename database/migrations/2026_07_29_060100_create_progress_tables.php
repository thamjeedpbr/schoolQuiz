<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-subject and per-topic mastery, plus the XP ledger.
 *
 * user_subject_progress drives the difficulty band the feed serves from.
 * xp_transactions is append-only: student_profiles.xp_total is a cache of its sum,
 * and when the two disagree the ledger wins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_subject_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();

            // The band the feed serves from for this student in this subject.
            $table->enum('current_difficulty', ['easy', 'medium', 'hard'])->default('easy');

            $table->unsignedInteger('answered')->default(0);
            $table->unsignedInteger('correct')->default(0);
            $table->unsignedInteger('wrong')->default(0);
            $table->decimal('accuracy', 5, 2)->default(0);
            $table->decimal('mastery', 5, 2)->default(0);
            $table->unsignedSmallInteger('streak_correct')->default(0);

            // Rolling window used to decide promotion/demotion; reset on band change.
            $table->unsignedSmallInteger('band_answered')->default(0);
            $table->unsignedSmallInteger('band_correct')->default(0);

            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'subject_id']);
        });

        Schema::create('student_topic_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained()->cascadeOnDelete();

            $table->unsignedInteger('answered')->default(0);
            $table->unsignedInteger('correct')->default(0);
            $table->unsignedInteger('wrong')->default(0);
            $table->decimal('accuracy', 5, 2)->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'topic_id']);
        });

        Schema::create('xp_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->integer('amount');
            $table->string('reason', 50);
            $table->nullableMorphs('source');
            $table->timestamp('created_at')->nullable();

            $table->index(['student_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('xp_transactions');
        Schema::dropIfExists('student_topic_progress');
        Schema::dropIfExists('student_subject_progress');
    }
};
