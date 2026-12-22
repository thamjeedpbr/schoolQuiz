<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Subscriptions move from the account to the student, and plans gain an exam
 * category.
 *
 * Until now one subscription covered a whole family. Families with an LSS child
 * and a USS child need two plans at two prices, so each student now holds their
 * own subscription, one per exam category they have been in:
 *
 *  - `subscriptions.student_id` - whose access this is. `user_id` stays: it is
 *    the account that pays, and what the payments ledger hangs off.
 *  - `subscriptions.exam_category_id` - which category it is for. A student's
 *    access is the row for the category they are in NOW, so a class change into
 *    a new category starts a new trial rather than carrying a paid LSS plan into
 *    USS. Null for a student whose class maps to no category.
 *  - `plans.exam_category_id` - which category a plan is sold to. Null means any
 *    category (the free tier, the trial, a general plan).
 *  - `payments.student_id` / `exam_category_id` - what a checkout was FOR, so the
 *    webhook applies it to the right child even if it lands days later.
 *  - `whatsapp_chats.student_id` - which child a family's chat is playing as.
 *
 * The backfill copies each account's subscription onto every child it has, in
 * that child's current category. Nobody loses access they had: a family that was
 * paid up stays paid up for every child they had then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->foreignId('exam_category_id')->nullable()->after('code')
                ->constrained()->nullOnDelete();
        });

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->foreignId('student_id')->nullable()->after('user_id')
                ->constrained()->cascadeOnDelete();
            $table->foreignId('exam_category_id')->nullable()->after('student_id')
                ->constrained()->nullOnDelete();

            $table->index(['student_id', 'exam_category_id']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('student_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
            $table->foreignId('exam_category_id')->nullable()->after('student_id')
                ->constrained()->nullOnDelete();
        });

        // The child a family's WhatsApp chat is answering for, chosen with
        // "Switch child". Null: the account's default child.
        Schema::table('whatsapp_chats', function (Blueprint $table): void {
            $table->foreignId('student_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('whatsapp_chats', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('student_id');
        });

        // The copies made for second and later children go; the original row
        // (the one the payments point at) stays with its account.
        DB::table('subscriptions')
            ->whereNotNull('student_id')
            ->whereNotIn('id', DB::table('subscriptions')
                ->selectRaw('MIN(id)')
                ->groupBy('user_id'))
            ->delete();

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('exam_category_id');
            $table->dropConstrainedForeignId('student_id');
        });

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropIndex(['student_id', 'exam_category_id']);
            $table->dropConstrainedForeignId('exam_category_id');
            $table->dropConstrainedForeignId('student_id');
        });

        Schema::table('plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('exam_category_id');
        });
    }

    private function backfill(): void
    {
        $now = now();

        DB::table('subscriptions')->whereNull('student_id')->orderBy('id')
            ->chunkById(200, function ($subscriptions) use ($now): void {
                foreach ($subscriptions as $subscription) {
                    $students = DB::table('students')
                        ->where('user_id', $subscription->user_id)
                        ->orderByDesc('is_default')
                        ->orderBy('id')
                        ->get(['id', 'exam_category_id']);

                    // An account with no child keeps its row unattached; it
                    // grants nothing until a child exists, and the next child
                    // added gets a trial of its own.
                    if ($students->isEmpty()) {
                        continue;
                    }

                    // The existing row goes to the default child, so the
                    // payments that point at it still point at a real child.
                    $first = $students->shift();

                    DB::table('subscriptions')->where('id', $subscription->id)->update([
                        'student_id' => $first->id,
                        'exam_category_id' => $first->exam_category_id,
                    ]);

                    DB::table('payments')->where('subscription_id', $subscription->id)->update([
                        'student_id' => $first->id,
                        'exam_category_id' => $first->exam_category_id,
                    ]);

                    // Every other child gets a copy of what the family had.
                    foreach ($students as $student) {
                        $copy = (array) $subscription;
                        unset($copy['id']);

                        $id = DB::table('subscriptions')->insertGetId([
                            ...$copy,
                            'student_id' => $student->id,
                            'exam_category_id' => $student->exam_category_id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        DB::table('subscription_events')->insert([
                            'subscription_id' => $id,
                            'user_id' => $subscription->user_id,
                            'type' => 'granted',
                            'summary' => 'Copied from the family subscription when plans moved to each student.',
                            'performed_by' => null,
                            'performed_by_name' => null,
                            'reason' => null,
                            'changes' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            });
    }
};
