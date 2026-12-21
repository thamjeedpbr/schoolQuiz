<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The WhatsApp assistant (docs/whatsapp-assistant.md).
 *
 * One row per number that has messaged us. Nothing of what was said is kept: the
 * row exists to know when the 24-hour reply window closes, and (from step 2) where
 * a chat is in a run of questions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_chats', function (Blueprint $table): void {
            $table->id();
            // Bare national digits, like users.phone.
            $table->string('phone', 20)->unique();
            // As WhatsApp gave it (91…), which is what a reply is sent to.
            $table->string('wa_id', 20);
            // Not a foreign key on purpose: a number can message us before it has
            // an account, and an account can change its number. Looked up again
            // on every message; this is only a convenience for the panel.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The family's own last message - WhatsApp allows our free-form
            // replies for 24 hours after it.
            $table->timestamp('last_inbound_at')->nullable();
            // Step 2: where the chat is in a run of questions.
            $table->json('state')->nullable();
            $table->timestamps();
        });

        Schema::table('phone_verifications', function (Blueprint $table): void {
            // A proof the assistant issues behind a link button: spendable only
            // until this moment. Null keeps the ordinary spend_within window.
            $table->timestamp('usable_until')->nullable()->after('consumed_at');
        });
    }

    public function down(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table): void {
            $table->dropColumn('usable_until');
        });

        Schema::dropIfExists('whatsapp_chats');
    }
};
