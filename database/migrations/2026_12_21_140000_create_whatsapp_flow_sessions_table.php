<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The WhatsApp forms (registration and questions) - docs/whatsapp-assistant.md.
 *
 * A form we send carries our own one-time flow_token. QuikPair forwards each
 * screen with that token and nothing we can trust about who is filling it in, so
 * the token's row is what says which number the account is for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_flow_sessions', function (Blueprint $table): void {
            $table->id();
            // sha256 of the token - the token itself travels through Meta and QuikPair.
            $table->char('token_hash', 64)->unique();
            $table->string('purpose', 16);
            // Bare national digits: the number the form was sent to.
            $table->string('phone', 20)->index();
            $table->string('wa_id', 20);
            // Answers so far, screen by screen. The password is never kept here.
            $table->json('answers')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('quikpair_connections', function (Blueprint $table): void {
            // The registration form as QuikPair and Meta know it.
            $table->string('register_flow_id', 64)->nullable();
            $table->string('register_meta_flow_id', 64)->nullable();
            // published | draft (Meta found problems) | null (not set up)
            $table->string('register_flow_status', 32)->nullable();
            $table->json('register_flow_errors')->nullable();
            // The questions form, the same way.
            $table->string('quiz_flow_id', 64)->nullable();
            $table->string('quiz_meta_flow_id', 64)->nullable();
            $table->string('quiz_flow_status', 32)->nullable();
            $table->json('quiz_flow_errors')->nullable();
            // Signs QuikPair's forwarded form requests. Encrypted at rest.
            $table->text('flow_data_secret')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quikpair_connections', function (Blueprint $table): void {
            $table->dropColumn(['register_flow_id', 'register_meta_flow_id', 'register_flow_status', 'register_flow_errors',
                'quiz_flow_id', 'quiz_meta_flow_id', 'quiz_flow_status', 'quiz_flow_errors', 'flow_data_secret']);
        });

        Schema::dropIfExists('whatsapp_flow_sessions');
    }
};
