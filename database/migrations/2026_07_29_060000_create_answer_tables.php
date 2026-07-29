<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a student has seen, what they answered, and what it earned them.
 *
 *  student_question_states - one row per (student, question): the repeat rule.
 *  question_responses   - append-only, one row per answer ever submitted. This is
 *                         the permanent record: which option they picked, whether
 *                         it was right, how long it took, what it scored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_question_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();

            $table->enum('status', ['served', 'correct', 'wrong'])->default('served');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('wrong_attempts')->default(0);

            $table->timestamp('served_at')->nullable();          // handed out, unanswered
            $table->timestamp('first_answered_at')->nullable();
            $table->timestamp('last_answered_at')->nullable();
            $table->timestamp('next_review_at')->nullable();     // set when wrong
            $table->timestamp('retired_at')->nullable();         // set when correct - never served again

            $table->timestamps();

            // The feed's exclusion anti-join.
            $table->unique(['student_id', 'question_id']);
            $table->index(['student_id', 'status', 'next_review_at']);
            $table->index(['status', 'served_at']);              // stale-serve release
        });

        Schema::create('question_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();

            // Copied from the question so reports never have to join back.
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('topic_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('difficulty', ['easy', 'medium', 'hard']);

            // Exactly what the student submitted - the permanent record of their
            // choice, kept even when the question is later edited or archived.
            $table->json('answer');
            $table->boolean('is_correct');
            $table->unsignedSmallInteger('points_awarded')->default(0);
            $table->unsignedSmallInteger('xp_awarded')->default(0);
            $table->unsignedInteger('time_taken_ms')->default(0);

            $table->boolean('is_first_attempt')->default(true);
            // Only first attempts score. Wrong-then-right must not inflate points.
            $table->boolean('is_scored')->default(false);

            // The student's grouping AT ANSWER TIME, so historical rankings stay
            // correct after they change school or move up a class.
            $table->foreignId('student_grade_id')->nullable()->constrained('grades')->nullOnDelete();
            $table->foreignId('exam_category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sub_district_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('state_id')->nullable()->constrained()->nullOnDelete();

            $table->timestamp('answered_at');
            $table->timestamps();

            $table->index(['student_id', 'answered_at']);
            $table->index('answered_at');
            $table->index('question_id');
            $table->index(['subject_id', 'answered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_responses');
        Schema::dropIfExists('student_question_states');
    }
};
