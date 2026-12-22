<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push notifications through Firebase Cloud Messaging.
 *
 * `device_tokens.locale` is the language the app was in when it registered: a
 * push is shown by the phone's own system tray before the app has a chance to
 * pick a language, so it has to be sent already in one.
 *
 * `push_broadcasts` is the record of every announcement an administrator sent
 * from the panel - who sent what to whom, and how many phones took it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('locale', 5)->nullable()->after('platform');
        });

        Schema::create('push_broadcasts', function (Blueprint $table): void {
            $table->id();
            // {"ml": ..., "en": ...}, like every other notification.
            $table->json('title');
            $table->json('body');

            // Who it went to. All null: every family. A class and/or a medium
            // narrows to accounts with a child in it; user_id is one account.
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();
            $table->string('medium', 2)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('queued');

            $table->unsignedInteger('accounts')->default(0);
            $table->unsignedInteger('devices')->default(0);
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedInteger('failed')->default(0);

            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_broadcasts');

        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropColumn('locale');
        });
    }
};
