<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `provider` was a MySQL enum listing the three providers that existed on day
 * one. It is now a plain string.
 *
 * The list grew the first week - OpenRouter, Groq, DeepSeek and GitHub Models
 * all speak OpenAI's dialect, so adding one is a single enum case in PHP. A
 * database enum would have turned each of those into a schema migration, and a
 * column that has to be altered every time a case is added is the wrong column
 * type. App\Enums\AiProvider is the source of truth; the form only ever offers
 * its cases, and Rule::enum validates against them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_models', function (Blueprint $table): void {
            $table->string('provider', 30)->change();
        });
    }

    public function down(): void
    {
        Schema::table('ai_models', function (Blueprint $table): void {
            $table->enum('provider', ['anthropic', 'openai', 'gemini'])->change();
        });
    }
};
