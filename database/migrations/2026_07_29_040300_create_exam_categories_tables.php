<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exam categories - LSS, USS, NMMS and anything added later.
 *
 * A category is defined entirely by data: an admin creates it and ticks which
 * classes belong to it (LSS <- classes 1-4, USS <- 5-7, NMMS <- 8-10). Adding a
 * fourth category, or moving a class between categories, is a data change, not a
 * code change.
 *
 * A student's category is derived from their class. Where a class belongs to more
 * than one category, the lowest `order` wins - that is the priority column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();        // LSS, USS, NMMS
            $table->json('name');                         // {"ml": ..., "en": ...}
            $table->string('short_name', 30)->nullable();
            $table->json('description')->nullable();
            $table->string('icon', 255)->nullable();

            // Priority when a class belongs to several categories: lowest wins.
            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'order']);
        });

        // Which classes make up a category. This is the "dynamic condition" -
        // there is no hard-coded "class <= 4 means LSS" anywhere in the code.
        Schema::create('exam_category_grade', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('exam_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_id')->constrained()->cascadeOnDelete();

            $table->unique(['exam_category_id', 'grade_id']);
            $table->index('grade_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_category_grade');
        Schema::dropIfExists('exam_categories');
    }
};
