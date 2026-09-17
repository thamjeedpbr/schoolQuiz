<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The daily quiz: one fixed set of questions a day per class and medium.
 *
 * This is the one deliberate exception to "there are no quizzes" - see
 * docs/daily-quiz.md. Everything else in the product is the feed; this is a
 * shared daily event, so it needs what the feed refuses to have: a fixed set
 * that is the same for every child in a class, and a record that a child has
 * already answered a question in it today.
 *
 * Answers still write an ordinary `question_responses` row, so points, XP,
 * streaks and every leaderboard include them. What they do NOT touch is
 * `student_question_states`: a daily answer neither retires a question nor
 * puts it on the review ladder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_quizzes', function (Blueprint $table): void {
            $table->id();

            // The PeriodKey::day() the set belongs to.
            $table->date('date');
            $table->foreignId('grade_id')->constrained()->cascadeOnDelete();
            // One medium per set, like a question group: a Malayalam class and
            // an English class get different sets.
            $table->enum('medium', ['ml', 'en']);

            $table->timestamps();

            // What makes the set shared: the first request of the day creates
            // it, and every later one - including a concurrent one - finds it.
            $table->unique(['date', 'grade_id', 'medium']);
        });

        Schema::create('daily_quiz_question', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_quiz_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['daily_quiz_id', 'question_id']);
            $table->index(['daily_quiz_id', 'position']);
        });

        Schema::create('daily_quiz_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_quiz_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_response_id')->nullable()->constrained()->nullOnDelete();

            $table->boolean('is_correct');
            $table->unsignedInteger('points_awarded')->default(0);
            $table->timestamp('answered_at');

            $table->timestamps();

            // "Once" is enforced here, not only in code: a double-tap on a slow
            // connection hits this index and the second answer is refused.
            $table->unique(['daily_quiz_id', 'student_id', 'question_id']);
            $table->index(['student_id', 'daily_quiz_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_quiz_answers');
        Schema::dropIfExists('daily_quiz_question');
        Schema::dropIfExists('daily_quizzes');
    }
};
