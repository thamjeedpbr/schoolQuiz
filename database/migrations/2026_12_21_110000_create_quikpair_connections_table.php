<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The link to our QuikPair account, made with "Connect with QuikPair" in the
 * panel. One live row at most; disconnecting deletes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quikpair_connections', function (Blueprint $table): void {
            $table->id();
            $table->text('api_key');                 // encrypted cast
            $table->string('base_url');
            $table->json('abilities')->nullable();
            $table->boolean('allow_paid')->default(false);

            // From GET /account.
            $table->string('phone_number_id')->nullable();
            $table->string('display_phone_number')->nullable();
            $table->string('verified_name')->nullable();
            $table->string('quality_rating', 16)->nullable();
            $table->string('account_status', 32)->nullable();

            // Our endpoint registered at QuikPair.
            $table->string('webhook_endpoint_id')->nullable();
            $table->text('webhook_secret')->nullable(); // encrypted cast
            $table->string('webhook_error')->nullable();

            // The AUTHENTICATION template used for OTP sends.
            $table->string('otp_template_name')->nullable();
            $table->string('otp_template_language', 15)->nullable();
            $table->string('otp_template_status', 16)->nullable();
            $table->string('otp_template_error')->nullable();

            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quikpair_connections');
    }
};
