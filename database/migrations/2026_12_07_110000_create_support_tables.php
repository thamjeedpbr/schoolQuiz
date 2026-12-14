<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The help desk: a student reports a doubt, a wrong question or a technical
 * problem, and the conversation with an administrator continues in one thread
 * until it is resolved. See docs/help-desk.md.
 *
 * A ticket belongs to a STUDENT (the child who saw the problem) and records the
 * account too, because the reply notification lands in the account's inbox.
 * Class, level and the question's subject are copied at the moment of reporting,
 * so the admin sees what the child saw even after they move up a class.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('category', 30);
            $table->string('status', 20)->default('new');

            // What the problem is about. All optional: "the app crashed" has no
            // question. Null-on-delete so a deleted question keeps its reports.
            $table->foreignId('question_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('level_id')->nullable()->constrained()->nullOnDelete();

            // The student as they were when reporting.
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('student_level')->nullable();

            $table->string('last_message_preview', 160)->nullable();
            $table->timestamp('last_message_at')->nullable();
            // Who has something they have not read yet.
            $table->boolean('unread_by_student')->default(false);
            $table->boolean('unread_by_admin')->default(true);

            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['student_id', 'last_message_at']);
            $table->index(['status', 'last_message_at']);
            // "How many children reported this question?"
            $table->index(['question_id', 'status']);
        });

        Schema::create('support_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->string('sender', 10);
            // The administrator who replied, or the account the student is on.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body')->nullable();
            $table->timestamps();

            $table->index(['support_ticket_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_tickets');
    }
};
