<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each exam category has its own subjects and its own level ladder, so a
 * subject code and a level number are unique within a category, not across
 * all of them: LSS and USS can each have MATHS and each have a level 1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table): void {
            $table->unique(['exam_category_id', 'code']);
            $table->dropUnique(['code']);
        });

        Schema::table('levels', function (Blueprint $table): void {
            $table->unique(['exam_category_id', 'level_number']);
            $table->dropUnique(['level_number']);
        });
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table): void {
            $table->unique(['code']);
            $table->dropUnique(['exam_category_id', 'code']);
        });

        Schema::table('levels', function (Blueprint $table): void {
            $table->unique(['level_number']);
            $table->dropUnique(['exam_category_id', 'level_number']);
        });
    }
};
