<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reset codes delivered over WhatsApp, for accounts that registered with a phone
 * number and no email address.
 *
 * Kept separate from `password_reset_tokens` rather than widening it: that table
 * is keyed by email and owned by the framework, and the two flows do not share a
 * lifecycle - a WhatsApp code needs its own attempt counter, resend cooldown and
 * daily cap, because the endpoint is unauthenticated and sends on our own number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_otps', function (Blueprint $table): void {
            $table->id();

            // Bare national digits, exactly as `users.phone` stores them.
            // Sanitizer::phone() has already stripped +91 / 0091 / a leading 0,
            // so one number cannot hold two live codes by being typed differently.
            $table->string('phone', 20)->index();

            // Hashed: a leaked database row must not be a working reset code.
            $table->string('otp_hash');

            // A 6-digit code is 10^6 combinations - trivial to walk through
            // unthrottled, safe in five tries. This counter is what makes it safe.
            $table->unsignedTinyInteger('attempts')->default(0);

            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();

            // Kept for abuse investigation only. Never shown to a client.
            $table->string('request_ip', 45)->nullable();

            $table->timestamps();

            // The lookup every request makes: newest live code for this number.
            $table->index(['phone', 'consumed_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_otps');
    }
};
