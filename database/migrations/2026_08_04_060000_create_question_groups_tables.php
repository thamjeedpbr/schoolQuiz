<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A curated set of questions, sitting alongside the feed rather than replacing it.
 *
 * This is NOT the `quizzes` table the architecture rules out. Nothing here is an
 * attempt, a paper or a score: a group points at questions already in the bank,
 * and answering one goes through RecordAnswer into the same `question_responses`
 * and `student_question_states` rows as any other answer. Points, the decay
 * ladder, streaks and all seven leaderboards are untouched.
 *
 * What it adds is content the feed cannot express. A comprehension passage or a
 * video only makes sense read or watched *before* its questions, and the feed
 * hands out one unrelated question at a time - so that pairing has to live
 * somewhere, and this is it.
 *
 * A group is content, not chrome: like a question it is written in ONE medium
 * (see the bilingual rule), so its name, description and passage are plain text
 * rather than the `{"ml": …, "en": …}` JSON used for interface labels. A child
 * is served only groups in their own medium.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_groups', function (Blueprint $table): void {
            $table->id();

            $table->enum('type', ['quiz', 'read_and_answer', 'watch_and_answer'])->default('quiz');

            // One medium per group, exactly like a question. A Malayalam passage
            // is not an English passage with a translated title.
            $table->enum('medium', ['ml', 'en'])->default('ml');

            $table->string('name', 200);
            $table->text('description')->nullable();

            // The passage for read_and_answer. Long, because it is a passage.
            $table->longText('reference_text')->nullable();

            // The video for watch_and_answer.
            $table->string('video_url', 500)->nullable();

            // Same targeting semantics as the bank: null grade means "any class",
            // which is right for general knowledge and reasoning.
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('exam_category_id')->nullable()->constrained()->nullOnDelete();

            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);

            // A scheduled run, same rule as banners: a null bound is an open one,
            // so a group with neither date runs for as long as it is active.
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // The listing query is "active, in window, this medium, this class".
            $table->index(['is_active', 'medium', 'grade_id']);
            $table->index(['starts_at', 'ends_at']);
            $table->index(['is_active', 'order']);
        });

        // Which questions are in a group, and in what order they are asked.
        Schema::create('question_group_question', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('question_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('order')->default(0);
            $table->timestamps();

            $table->unique(['question_group_id', 'question_id']);
            $table->index(['question_group_id', 'order']);
            $table->index('question_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_group_question');
        Schema::dropIfExists('question_groups');
    }
};
