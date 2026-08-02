<?php

declare(strict_types=1);

use App\Enums\AiBatchStatus;
use App\Enums\AiProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI question generation.
 *
 * `ai_models` is the dynamic model registry - an administrator adds "Claude
 * Sonnet" or "Gemini Flash" with its API key from the panel, no deploy. The key
 * is TEXT because it is stored through Laravel's `encrypted` cast, and
 * ciphertext is much longer than the key itself.
 *
 * `ai_generation_batches` is one row per "Generate" click: the request, the
 * generated drafts awaiting human review (as JSON - they are not questions yet),
 * token spend, and what was eventually confirmed. Kept forever as the audit of
 * what the AI wrote and who let it into the bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_models', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->enum('provider', AiProvider::values());
            $table->string('model_id', 150);
            $table->text('api_key');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_generation_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ai_model_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();

            $table->enum('status', AiBatchStatus::values())->default(AiBatchStatus::Pending->value);

            // The request, kept verbatim so the history screen can say exactly
            // what was asked for even after the taxonomy rows are renamed.
            $table->unsignedSmallInteger('count');
            $table->json('mediums');                       // ["ml"], ["en"] or both
            $table->string('type', 30);
            $table->string('difficulty', 20);
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('topic_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('exam_category_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('source', 150)->nullable();
            $table->string('instructions', 2000)->nullable();

            // The output: drafts awaiting review, then what a human confirmed.
            $table->json('drafts')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('prompt_tokens')->nullable();
            $table->unsignedInteger('completion_tokens')->nullable();
            $table->json('confirmed_question_ids')->nullable();

            $table->timestamps();

            $table->index(['requested_by', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_generation_batches');
        Schema::dropIfExists('ai_models');
    }
};
