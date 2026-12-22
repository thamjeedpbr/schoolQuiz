<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a family is signed in on, for the admin student page.
 *
 * `device` is Support\ClientDevice::toArray() - make, model, system, browser and
 * app version, whatever the client said. Display only, so nothing indexes it.
 *
 * `device_tokens.personal_access_token_id` is the sign-in that registered for
 * push. One sign-in is one installed app, so it has one push token: when Firebase
 * hands out a new one the old row is dropped rather than pushed to as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->json('device')->nullable()->after('abilities');
            $table->string('ip_address', 45)->nullable()->after('device');
            $table->string('user_agent', 255)->nullable()->after('ip_address');
        });

        Schema::table('sign_ins', function (Blueprint $table): void {
            $table->json('device')->nullable()->after('device_name');
        });

        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->foreignId('personal_access_token_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
            $table->json('device')->nullable()->after('platform');
            $table->string('ip_address', 45)->nullable()->after('device');
            $table->timestamp('last_push_at')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('personal_access_token_id');
            $table->dropColumn(['device', 'ip_address', 'last_push_at']);
        });

        Schema::table('sign_ins', function (Blueprint $table): void {
            $table->dropColumn('device');
        });

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropColumn(['device', 'ip_address', 'user_agent']);
        });
    }
};
