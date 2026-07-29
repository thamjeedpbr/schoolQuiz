<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reset credential is a short numeric code, because the app is a phone app and
 * a child is going to read it off an email and type it in - a signed URL is not
 * usable there.
 *
 * A six-digit code is guessable in a way a 64-character token is not, so the code
 * gets a wrong-guess counter and burns itself after a few misses. Rate limiting
 * alone is not enough: it caps guesses per minute, not per code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table): void {
            $table->unsignedTinyInteger('attempts')->default(0)->after('token');
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table): void {
            $table->dropColumn('attempts');
        });
    }
};
