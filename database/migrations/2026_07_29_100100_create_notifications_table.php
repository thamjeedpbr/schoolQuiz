<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel's database notification channel.
 *
 * Notifications are addressed to the ACCOUNT, because that is what owns the
 * devices a push lands on. Which child a notification is about lives in the
 * payload as `student_id`, so a parent with three children can filter their
 * inbox down to one of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            // json rather than Laravel's default text: the inbox filters by the
            // child a notification is about, and `data->student_id` needs a real
            // JSON column to be queryable.
            $table->json('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // The inbox query: newest first, unread first.
            $table->index(['notifiable_type', 'notifiable_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
