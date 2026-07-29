<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The question bank.
 *
 * A question is written in ONE medium. The Malayalam version and the English
 * version of the same question are separate rows, entered independently - which is
 * how real LSS/USS papers arrive. `translation_group_id` optionally marks two rows
 * as the same question so a student is never served both.
 *
 * That is deliberately different from grades/subjects/topics, whose names stay
 * bilingual JSON: those are interface labels, not content.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table): void {
            $table->id();

            // The medium this question is written in. A student is only ever served
            // questions matching their own medium.
            $table->enum('medium', ['ml', 'en'])->default('ml');

            // Shared by the ml and en versions of the same question. Null for a
            // question that exists in only one medium.
            $table->uuid('translation_group_id')->nullable();

            $table->foreignId('grade_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->nullable()->constrained()->nullOnDelete();
            // Optional tag, e.g. "LSS 2024 past paper" - not what decides the feed.
            $table->foreignId('exam_category_id')->nullable()->constrained()->nullOnDelete();

            $table->enum('type', ['mcq', 'true_false', 'image_identify', 'match', 'fill_blank']);
            $table->enum('difficulty', ['easy', 'medium', 'hard'])->default('easy');

            $table->text('body');
            // Per-type answer data: match pairs, fill-in-the-blank accepted answers.
            $table->json('payload')->nullable();
            // Shown only after the student has answered.
            $table->text('explanation')->nullable();

            $table->unsignedSmallInteger('points')->nullable();   // overrides the difficulty default
            $table->enum('status', ['draft', 'active', 'inactive', 'archived'])->default('draft');
            $table->boolean('is_premium')->default(false);

            $table->smallInteger('year')->nullable();             // past-paper year
            $table->string('source', 150)->nullable();
            $table->json('tags')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();

            // Cached usage stats - power admin question-quality reports.
            $table->unsignedInteger('served_count')->default(0);
            $table->unsignedInteger('correct_count')->default(0);
            $table->unsignedInteger('wrong_count')->default(0);
            $table->unsignedInteger('avg_time_ms')->default(0);

            $table->timestamps();

            // The exact shape of the feed query - the index that matters most.
            $table->index(['status', 'medium', 'subject_id', 'grade_id', 'difficulty'], 'questions_feed_index');
            $table->index(['status', 'medium', 'grade_id']);
            $table->index(['subject_id', 'topic_id']);
            $table->index('exam_category_id');
            $table->index('translation_group_id');
        });

        Schema::create('question_options', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->boolean('is_correct')->default(false);
            $table->unsignedTinyInteger('order')->default(0);
            $table->timestamps();

            $table->index(['question_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('questions');
    }
};
