<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Classes, subjects and topics.
 *
 * Subjects are global rather than per-class: a class-6 student is served questions
 * from classes 1-6, so the same subject has to span classes. grade_subject records
 * which subjects actually exist for each class.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grades', function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('number')->unique();     // class 1..10
            $table->json('name');                                 // {"ml": ..., "en": ...}
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subjects', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->json('name');
            $table->string('icon', 255)->nullable();
            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('grade_subject', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grade_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('order')->default(0);

            $table->unique(['grade_id', 'subject_id']);
        });

        Schema::create('topics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('parent_id')->nullable()          // chapter -> sub-topic
                ->constrained('topics')->cascadeOnDelete();
            $table->json('name');
            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['subject_id', 'grade_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topics');
        Schema::dropIfExists('grade_subject');
        Schema::dropIfExists('subjects');
        Schema::dropIfExists('grades');
    }
};
