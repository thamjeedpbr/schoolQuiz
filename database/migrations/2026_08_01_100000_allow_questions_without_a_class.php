<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A question may belong to no class at all.
 *
 * The cumulative rule - a class-6 student gets classes 1 to 6 - is about
 * questions PITCHED at a class. General knowledge, current affairs and reasoning
 * puzzles are not: they suit any child, and forcing them into a class either
 * hides them from younger students or floods older ones with the same rows
 * duplicated ten times.
 *
 * Null therefore means "any class", and ServeQuestions treats it as always
 * eligible. It is a deliberate value, not missing data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->foreignId('grade_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows with no class have nowhere sensible to go, so they are removed
        // rather than silently reassigned to a class nobody chose.
        Schema::table('questions', function (Blueprint $table): void {
            $table->foreignId('grade_id')->nullable(false)->change();
        });
    }
};
