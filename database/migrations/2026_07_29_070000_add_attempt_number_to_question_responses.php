<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which try this answer was.
 *
 * A correct answer scores on any attempt, with the value decaying each time, so
 * reports need to know whether a question was cracked first time or on the third
 * go - "how many students get this right eventually" is a different question from
 * "how many get it right straight away".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_responses', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempt_number')->default(1)->after('is_first_attempt');
        });
    }

    public function down(): void
    {
        Schema::table('question_responses', function (Blueprint $table): void {
            $table->dropColumn('attempt_number');
        });
    }
};
