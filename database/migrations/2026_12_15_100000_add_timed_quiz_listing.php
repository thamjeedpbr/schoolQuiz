<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which subjects and exam categories the Timed Quiz offers.
 *
 * On by default, so the Timed Quiz keeps covering the whole bank until an
 * administrator unticks something.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table): void {
            $table->boolean('in_timed_quiz')->default(true)->after('is_active');
        });

        Schema::table('exam_categories', function (Blueprint $table): void {
            $table->boolean('in_timed_quiz')->default(true)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('subjects', fn (Blueprint $table) => $table->dropColumn('in_timed_quiz'));
        Schema::table('exam_categories', fn (Blueprint $table) => $table->dropColumn('in_timed_quiz'));
    }
};
