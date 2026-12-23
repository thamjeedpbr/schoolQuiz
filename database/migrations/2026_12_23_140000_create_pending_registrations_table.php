<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sign-ups waiting for their WhatsApp number to be proven. Temporary: the
        // details go as soon as the account exists, the row a day later.
        Schema::create('pending_registrations', function (Blueprint $table): void {
            $table->id();
            // The registration ID in the family's WhatsApp message.
            $table->string('registration_id', 16)->unique();
            $table->foreignId('phone_verification_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('phone', 20)->index();
            // Everything typed in the form, encrypted; the password only as its hash.
            $table->text('details')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_registrations');
    }
};
