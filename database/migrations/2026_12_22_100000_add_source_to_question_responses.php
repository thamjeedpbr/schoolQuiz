<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an answer was given (App\Enums\AnswerSource). Every existing row came
 * from the app or predates WhatsApp questions closely enough to count as such.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('question_responses', function (Blueprint $table): void {
            $table->string('source', 16)->default('app')->after('is_scored');
        });
    }

    public function down(): void
    {
        Schema::table('question_responses', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
