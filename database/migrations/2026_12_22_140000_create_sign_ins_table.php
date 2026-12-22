<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every time an account signs in, and how - password, OTP, WhatsApp - so support
 * can see from a student's page how the family actually gets in.
 *
 * Append-only and pruned after `quiz.sign_ins.retention_days`. It is a support
 * aid, not an audit trail: nothing reads it to decide what anyone may do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_ins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The child the new token is bound to; null for an account-level token.
            $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 30);
            $table->string('device_name', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_ins');
    }
};
