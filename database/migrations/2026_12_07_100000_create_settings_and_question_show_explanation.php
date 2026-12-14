<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a student sees the explanation after answering - decided twice.
 *
 * `settings` holds switches an administrator flips from the panel without a
 * deploy: one row per key, the value as JSON. A key with no row falls back to
 * config/quiz.php (`quiz.settings`), so a fresh install behaves sensibly.
 *
 * `questions.show_explanation` is the per-question half. True by default, so
 * every existing question keeps its explanation; the site-wide switch still has
 * to be on for any of them to be shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('questions', function (Blueprint $table): void {
            $table->boolean('show_explanation')->default(true)->after('explanation');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropColumn('show_explanation');
        });

        Schema::dropIfExists('settings');
    }
};
