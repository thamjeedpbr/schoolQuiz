<?php

declare(strict_types=1);

use App\Enums\SubscriptionEventType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The history of one subscription.
 *
 * Append-only. It exists because administrators can now grant access by hand,
 * and "who gave this family three slots, when, and why" is a question that will
 * be asked - by support, by whoever reconciles the books, and eventually by the
 * family themselves.
 *
 * `performed_by` is null when the system did it: a trial starting, a nightly
 * sweep expiring a row. A name in that column means a person decided.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->enum('type', SubscriptionEventType::values());
            $table->string('summary', 255);

            // Null = the system. Set = the administrator who did it.
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            // Their name, copied. The FK nulls out if that administrator is ever
            // removed, and an audit trail that forgets who acted is not one.
            $table->string('performed_by_name', 150)->nullable();
            $table->string('reason', 500)->nullable();

            // What actually changed, so the row explains itself years later
            // without needing the code that wrote it.
            $table->json('changes')->nullable();

            $table->timestamps();

            $table->index(['subscription_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
    }
};
