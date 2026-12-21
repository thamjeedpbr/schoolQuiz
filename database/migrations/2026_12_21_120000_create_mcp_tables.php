<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI connectors (the admin MCP server): OAuth clients registered by AI
 * assistants, short-lived authorization codes, one row per connected assistant,
 * and an audit trail of every tool it ran. Tokens are stored as SHA-256 hashes
 * only - a database dump does not hand anybody a working token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_clients', function (Blueprint $table): void {
            $table->id();
            $table->string('client_id', 80)->unique();
            $table->string('client_secret_hash', 64)->nullable();
            $table->string('name', 200);
            $table->json('redirect_uris');
            $table->string('client_uri', 500)->nullable();
            $table->string('logo_uri', 500)->nullable();
            $table->string('token_endpoint_auth_method', 40)->default('none');
            $table->string('registration_ip', 45)->nullable();
            $table->timestamps();
        });

        Schema::create('mcp_auth_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->foreignId('mcp_client_id')->constrained('mcp_clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('redirect_uri', 1000);
            $table->string('code_challenge', 128);
            $table->string('access', 10);
            $table->string('resource', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mcp_connections', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mcp_client_id')->nullable()->constrained('mcp_clients')->nullOnDelete();
            $table->string('name', 200);                    // "Claude", "ChatGPT", or a personal token's label
            $table->string('type', 10)->default('oauth');   // oauth | token
            $table->string('access', 10)->default('write'); // read | write
            $table->string('token_prefix', 20);
            $table->string('access_token_hash', 64)->unique();
            $table->timestamp('access_expires_at')->nullable();
            $table->string('refresh_token_hash', 64)->nullable()->unique();
            $table->string('previous_refresh_token_hash', 64)->nullable()->index();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('refresh_rotated_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->string('last_user_agent', 300)->nullable();
            $table->unsignedInteger('calls_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mcp_tool_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mcp_connection_id')->constrained('mcp_connections')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool', 60);
            // What it touched, e.g. "questions 12, 13" - for the activity list.
            $table->string('summary', 300)->nullable();
            $table->boolean('is_error')->default(false);
            $table->string('error', 300)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['mcp_connection_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_tool_calls');
        Schema::dropIfExists('mcp_connections');
        Schema::dropIfExists('mcp_auth_codes');
        Schema::dropIfExists('mcp_clients');
    }
};
