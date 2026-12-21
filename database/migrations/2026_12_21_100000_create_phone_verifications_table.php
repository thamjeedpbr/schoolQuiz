<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_verifications', function (Blueprint $table): void {
            $table->id();
            // The public handle the app holds and polls with. Unguessable on its
            // own - the numeric id is never exposed.
            $table->string('reference', 64)->unique();
            $table->string('purpose', 16);
            $table->string('method', 16);
            // Bare national digits, like users.phone.
            $table->string('phone', 20)->index();
            // `otp` method: bcrypt of the six-digit code the student types in.
            $table->string('otp_hash')->nullable();
            // `whatsapp` method: sha256 of the code in the message the student
            // sends us. High entropy, so a plain hash is enough and is indexable.
            $table->char('claim_hash', 64)->nullable()->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('request_ip', 45)->nullable();
            $table->timestamps();

            $table->index(['phone', 'purpose', 'created_at']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('phone_verified_at')->nullable()->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('phone_verified_at');
        });

        Schema::dropIfExists('phone_verifications');
    }
};
